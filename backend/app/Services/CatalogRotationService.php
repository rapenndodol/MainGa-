<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Genre;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Menyiapkan "rotasi katalog": daftar game yang tampil di layar Jelajah
 * diacak secara deterministik dan diganti setiap N hari (default 4 hari).
 *
 * Konsep:
 *  - Satu periode rotasi disebut "bucket".
 *  - Tiap bucket memilih 1-2 genre sorotan secara deterministik.
 *  - Katalog diisi dari cache database lokal (pool) yang disegarkan dari RAWG
 *    hanya sekali per bucket, sehingga browsing tidak memanggil RAWG.
 *  - Urutan diacak dengan seed bucket agar stabil selama periode berjalan
 *    (pagination tidak berubah) tetapi berganti pada periode berikutnya.
 */
class CatalogRotationService
{
    public const CACHE_PREFIX = 'catalog_rotation_v1';

    /**
     * Jumlah maksimum game yang disimpan dalam satu daftar rotasi.
     */
    protected const MAX_ROTATION_SIZE = 500;

    /**
     * Jumlah maksimum game yang dipertimbangkan dari cache database.
     */
    protected const MAX_CANDIDATES = 800;

    /**
     * Batas minimum game pada genre sorotan agar katalog boleh difokuskan
     * ke genre tersebut. Bila kurang, seluruh katalog tetap dipakai.
     */
    protected const MIN_HIGHLIGHT_GAMES = 40;

    protected RawgService $rawgService;
    protected GameSyncService $gameSyncService;

    public function __construct(?RawgService $rawgService = null, ?GameSyncService $gameSyncService = null)
    {
        $this->rawgService = $rawgService ?? app(RawgService::class);
        $this->gameSyncService = $gameSyncService ?? app(GameSyncService::class);
    }

    /**
     * Panjang satu periode rotasi dalam hari.
     */
    public function rotationDays(): int
    {
        return max(1, (int) config('services.catalog.rotation_days', 4));
    }

    /**
     * Nomor bucket (periode rotasi) saat ini.
     */
    public function currentBucket(?Carbon $now = null): int
    {
        $now = $now ?? now();

        return intdiv($now->getTimestamp(), $this->rotationDays() * 86400);
    }

    /**
     * Waktu kapan rotasi berikutnya dimulai.
     */
    public function nextRotationAt(?Carbon $now = null): Carbon
    {
        $now = $now ?? now();
        $window = $this->rotationDays() * 86400;
        $nextTimestamp = ($this->currentBucket($now) + 1) * $window;

        return Carbon::createFromTimestamp($nextTimestamp, $now->getTimezone());
    }

    /**
     * Ambil (atau bangun) daftar rotasi untuk periode berjalan.
     *
     * @return array{bucket:int, ids:array<int,int>, genres:array<int,string>, rotation_days:int, rotate_at:string}
     */
    public function resolve(bool $force = false): array
    {
        $bucket = $this->currentBucket();
        $cacheKey = $this->cacheKey($bucket);

        if (! $force) {
            $cached = $this->cachedPayload($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        try {
            $lock = Cache::lock(self::CACHE_PREFIX . ':lock:' . $bucket, 120);

            return $lock->block(20, function () use ($cacheKey, $bucket, $force) {
                if (! $force) {
                    $cached = $this->cachedPayload($cacheKey);
                    if ($cached !== null) {
                        return $cached;
                    }
                }

                return $this->build($bucket, $cacheKey);
            });
        } catch (Throwable $e) {
            Log::warning('Rotasi katalog gagal memakai lock, membangun tanpa lock: ' . $e->getMessage());

            return $this->build($bucket, $cacheKey);
        }
    }

    /**
     * Bangun daftar rotasi: pilih genre sorotan, segarkan pool dari RAWG,
     * lalu susun urutan acak deterministik.
     */
    protected function build(int $bucket, string $cacheKey): array
    {
        $highlightGenres = $this->pickHighlightGenres($bucket);

        try {
            $this->refreshPool($highlightGenres);
        } catch (Throwable $e) {
            Log::warning('Rotasi katalog: gagal menyegarkan pool RAWG: ' . $e->getMessage());
        }

        $ids = [];
        try {
            $ids = $this->buildOrderedIds($bucket, $highlightGenres);
        } catch (Throwable $e) {
            Log::warning('Rotasi katalog: gagal menyusun daftar game: ' . $e->getMessage());
        }

        $payload = [
            'bucket' => $bucket,
            'ids' => array_values($ids),
            'genres' => $highlightGenres->pluck('nama')->values()->all(),
            'rotation_days' => $this->rotationDays(),
            'rotate_at' => $this->nextRotationAt()->toIso8601String(),
        ];

        // Simpan sedikit lebih lama dari periode rotasi agar tidak ada celah kosong
        // saat pergantian periode.
        Cache::put($cacheKey, $payload, now()->addDays($this->rotationDays())->addHours(6));

        return $payload;
    }

    /**
     * Pilih 1-2 genre sorotan secara deterministik berdasarkan bucket.
     */
    protected function pickHighlightGenres(int $bucket): Collection
    {
        $genres = Genre::query()
            ->orderBy('id')
            ->get(['id', 'nama', 'rawg_id']);

        if ($genres->isEmpty()) {
            return collect();
        }

        return $genres
            ->sortBy(fn (Genre $genre) => md5($bucket . ':genre:' . $genre->id))
            ->take(2)
            ->values();
    }

    /**
     * Segarkan pool game di cache database dari RAWG.
     * Hanya dipanggil sekali per bucket (8 request), jauh di bawah kuota RAWG.
     */
    protected function refreshPool(Collection $highlightGenres): void
    {
        $requests = [];

        // 2 halaman untuk masing-masing genre sorotan (maksimal 2 genre).
        foreach ($highlightGenres as $genre) {
            if (empty($genre->rawg_id)) {
                continue;
            }
            foreach ([1, 2] as $page) {
                $requests[] = [
                    'genres' => $genre->rawg_id,
                    'ordering' => '-rating',
                    'page' => $page,
                    'page_size' => 40,
                ];
            }
        }

        // Katalog umum: populer, rating tertinggi, dan rilisan terbaru.
        $requests[] = ['ordering' => '-added', 'page' => 1, 'page_size' => 40];
        $requests[] = ['ordering' => '-added', 'page' => 2, 'page_size' => 40];
        $requests[] = ['ordering' => '-rating', 'page' => 1, 'page_size' => 40];
        $requests[] = ['ordering' => '-released', 'page' => 1, 'page_size' => 40];

        // Batasi total waktu penyegaran agar request pertama pengguna tidak
        // menggantung ketika RAWG sedang lambat atau tidak dapat dijangkau.
        $startedAt = microtime(true);
        $budgetSeconds = 8.0;

        foreach ($requests as $params) {
            if ((microtime(true) - $startedAt) > $budgetSeconds) {
                Log::warning('Rotasi katalog: anggaran waktu penyegaran pool habis, sisa permintaan dilewati.');
                break;
            }

            try {
                $response = $this->rawgService->getGames($params);

                if ($response === null) {
                    // null menandakan kegagalan (bukan hasil kosong). Hentikan agar
                    // tidak menunggu timeout berulang kali saat RAWG sedang down.
                    Log::warning('Rotasi katalog: RAWG tidak dapat dijangkau, penyegaran pool dihentikan.');
                    break;
                }

                if (!empty($response['results'])) {
                    foreach ($response['results'] as $item) {
                        $this->gameSyncService->sync($item);
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Rotasi katalog: gagal mengambil data RAWG.', [
                    'params' => $params,
                    'error' => $e->getMessage(),
                ]);
                break;
            }
        }
    }

    /**
     * Susun urutan game yang deterministik untuk bucket berjalan.
     *
     * @return array<int,int>
     */
    protected function buildOrderedIds(int $bucket, Collection $highlightGenres): array
    {
        $highlightGenreIds = $highlightGenres->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $highlightGameIds = [];
        if (!empty($highlightGenreIds)) {
            $highlightGameIds = DB::table('game_genre')
                ->whereIn('genre_id', $highlightGenreIds)
                ->distinct()
                ->pluck('game_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $candidateIds = Game::query()
            ->orderByDesc('id')
            ->limit(self::MAX_CANDIDATES)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($candidateIds) && empty($highlightGameIds)) {
            return [];
        }

        $useHighlightOnly = count($highlightGameIds) >= self::MIN_HIGHLIGHT_GAMES;
        $poolIds = $useHighlightOnly
            ? array_slice($highlightGameIds, 0, self::MAX_ROTATION_SIZE)
            : $candidateIds;

        $highlightLookup = array_flip($highlightGameIds);

        // Urutkan berdasarkan hash(bucket + id) agar acak namun stabil.
        $decorated = [];
        foreach ($poolIds as $id) {
            $isHighlight = ($useHighlightOnly || isset($highlightLookup[$id])) ? '0' : '1';
            $decorated[] = [
                'key' => $isHighlight . md5($bucket . ':game:' . $id),
                'id' => $id,
            ];
        }

        usort($decorated, fn (array $a, array $b) => $a['key'] <=> $b['key']);

        return array_map(
            fn (array $row) => $row['id'],
            array_slice($decorated, 0, self::MAX_ROTATION_SIZE)
        );
    }

    /**
     * Baca payload rotasi dari cache bila valid.
     */
    protected function cachedPayload(string $cacheKey): ?array
    {
        $cached = Cache::get($cacheKey);

        if (!is_array($cached) || empty($cached['ids']) || !is_array($cached['ids'])) {
            return null;
        }

        return $cached;
    }

    protected function cacheKey(int $bucket): string
    {
        return self::CACHE_PREFIX . ':' . $bucket;
    }
}
