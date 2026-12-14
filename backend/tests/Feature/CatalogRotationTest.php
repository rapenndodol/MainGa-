<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Genre;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogRotationTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Carbon::setTestNow('2026-01-01 00:00:00');

        $this->user = User::factory()->create([
            'nama' => 'Test Gamer',
            'email' => 'catalog@test.com',
        ]);
        $this->token = $this->user->createToken('test_token')->plainTextToken;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
        ];
    }

    /**
     * Membuat sejumlah game dengan genre agar katalog lokal terisi.
     */
    protected function seedGames(int $count = 30): void
    {
        $genre = Genre::create(['nama' => 'Action', 'rawg_id' => 4]);
        Genre::create(['nama' => 'RPG', 'rawg_id' => 5]);
        Genre::create(['nama' => 'Adventure', 'rawg_id' => 3]);

        for ($i = 1; $i <= $count; $i++) {
            $game = Game::create([
                'rawg_id' => 1000 + $i,
                'judul' => 'Game ' . $i,
                'cover_url' => 'https://media.rawg.io/game' . $i . '.jpg',
                'rating' => 3.0 + ($i % 10) / 10,
                'tanggal_rilis' => '2020-01-01',
                'cached_at' => now(),
            ]);

            $game->genres()->attach($genre->id);
        }
    }

    /**
     * Katalog tanpa filter dilayani dari rotasi cache database, bukan RAWG.
     */
    public function test_catalog_mode_is_served_from_rotation_cache(): void
    {
        Http::fake();
        $this->seedGames(30);

        // Panggilan pertama menyiapkan (warm-up) rotasi untuk periode berjalan.
        $this->withHeaders($this->authHeaders())->getJson('/api/games')->assertStatus(200);

        // Reset catatan HTTP agar dapat memastikan permintaan berikutnya tidak memanggil RAWG.
        Http::fake();

        $response = $this->withHeaders($this->authHeaders())->getJson('/api/games');

        $response->assertStatus(200)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.pagination.total', 30)
            ->assertJsonPath('data.pagination.current_page', 1)
            ->assertJsonPath('data.rotation.rotation_days', 4)
            ->assertJsonStructure([
                'data' => [
                    'games' => [
                        '*' => ['id', 'rawg_id', 'judul', 'cover_url', 'rating', 'genres', 'platforms'],
                    ],
                    'rotation' => ['bucket', 'rotation_days', 'highlight_genres', 'rotate_at'],
                ],
            ]);

        $this->assertStringContainsString('rotasi', $response->json('message'));

        // Katalog tidak boleh memanggil RAWG karena sudah ada di cache database.
        Http::assertNothingSent();
    }

    /**
     * Urutan katalog stabil selama periode rotasi berjalan.
     */
    public function test_catalog_order_is_stable_within_the_same_bucket(): void
    {
        Http::fake();
        $this->seedGames(30);

        $first = $this->withHeaders($this->authHeaders())->getJson('/api/games?per_page=30');
        $second = $this->withHeaders($this->authHeaders())->getJson('/api/games?per_page=30');

        $first->assertStatus(200);
        $second->assertStatus(200);

        $firstIds = collect($first->json('data.games'))->pluck('id')->all();
        $secondIds = collect($second->json('data.games'))->pluck('id')->all();

        $this->assertSame($firstIds, $secondIds);
        $this->assertCount(30, $firstIds);
    }

    /**
     * Urutan katalog berganti ketika periode rotasi berikutnya dimulai.
     */
    public function test_catalog_order_rotates_on_the_next_bucket(): void
    {
        Http::fake();
        $this->seedGames(30);

        $before = $this->withHeaders($this->authHeaders())->getJson('/api/games?per_page=30');
        $before->assertStatus(200);
        $beforeIds = collect($before->json('data.games'))->pluck('id')->all();
        $beforeBucket = $before->json('data.rotation.bucket');

        Carbon::setTestNow(Carbon::parse('2026-01-01 00:00:00')->addDays(5));

        $after = $this->withHeaders($this->authHeaders())->getJson('/api/games?per_page=30');
        $after->assertStatus(200);
        $afterIds = collect($after->json('data.games'))->pluck('id')->all();
        $afterBucket = $after->json('data.rotation.bucket');

        $this->assertNotSame($beforeBucket, $afterBucket);
        $this->assertNotSame($beforeIds, $afterIds);
    }

    /**
     * Pagination katalog konsisten: halaman berbeda berisi game berbeda.
     */
    public function test_catalog_pagination_splits_the_rotation_list(): void
    {
        Http::fake();
        $this->seedGames(30);

        $page1 = $this->withHeaders($this->authHeaders())->getJson('/api/games?page=1&per_page=10');
        $page2 = $this->withHeaders($this->authHeaders())->getJson('/api/games?page=2&per_page=10');

        $page1->assertStatus(200)
            ->assertJsonPath('data.pagination.last_page', 3)
            ->assertJsonPath('data.pagination.per_page', 10);

        $ids1 = collect($page1->json('data.games'))->pluck('id')->all();
        $ids2 = collect($page2->json('data.games'))->pluck('id')->all();

        $this->assertCount(10, $ids1);
        $this->assertCount(10, $ids2);
        $this->assertEmpty(array_intersect($ids1, $ids2));
    }

    /**
     * Pencarian tetap memakai alur RAWG dan tidak terkena rotasi katalog.
     */
    public function test_search_request_is_not_affected_by_catalog_rotation(): void
    {
        $this->seedGames(30);

        Http::fake([
            'https://api.rawg.io/api/games*' => Http::response([
                'count' => 1,
                'results' => [
                    [
                        'id' => 9999,
                        'name' => 'Hasil Pencarian',
                        'background_image' => 'https://media.rawg.io/search.jpg',
                        'rating' => 4.2,
                        'released' => '2021-05-05',
                        'genres' => [['id' => 4, 'name' => 'Action']],
                        'platforms' => [['platform' => ['id' => 4, 'name' => 'PC']]],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->withHeaders($this->authHeaders())
            ->getJson('/api/games?search=Hasil');

        $response->assertStatus(200)
            ->assertJsonMissingPath('data.rotation')
            ->assertJsonPath('data.games.0.judul', 'Hasil Pencarian');

        Http::assertSentCount(1);
    }
}
