<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\GameResource;
use App\Http\Resources\LibraryEntryResource;
use App\Models\Game;
use App\Models\Genre;
use App\Models\LibraryEntry;
use App\Models\Platform;
use App\Models\PriceHistory;
use App\Models\WishlistAlert;
use App\Services\CatalogRotationService;
use App\Services\GameSyncService;
use App\Services\PriceService;
use App\Services\RawgService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class GameController extends Controller
{
    protected RawgService $rawgService;
    protected PriceService $priceService;
    protected CatalogRotationService $catalogRotationService;
    protected GameSyncService $gameSyncService;

    public function __construct(
        RawgService $rawgService,
        PriceService $priceService,
        CatalogRotationService $catalogRotationService,
        GameSyncService $gameSyncService
    ) {
        $this->rawgService = $rawgService;
        $this->priceService = $priceService;
        $this->catalogRotationService = $catalogRotationService;
        $this->gameSyncService = $gameSyncService;
    }

    /**
     * GET /api/genres
     * Daftar seluruh master genre untuk filter
     */
    public function genres(): JsonResponse
    {
        $genres = Genre::orderBy('nama', 'asc')->get(['id', 'nama', 'rawg_id']);

        return response()->json([
            'success' => true,
            'message' => 'Daftar genre berhasil diambil',
            'data'    => $genres,
        ], 200);
    }

    /**
     * GET /api/platforms
     * Daftar seluruh master platform untuk filter
     */
    public function platforms(): JsonResponse
    {
        $platforms = Platform::orderBy('nama', 'asc')->get(['id', 'nama', 'rawg_id']);

        return response()->json([
            'success' => true,
            'message' => 'Daftar platform berhasil diambil',
            'data'    => $platforms,
        ], 200);
    }

    /**
     * GET /api/games
     * Pencarian dan filter game dengan cache 7 hari di database dan cache query respons
     */
    public function index(Request $request): JsonResponse
    {
        $search   = trim((string) $request->input('search', ''));
        $genre    = $request->input('genre');
        $platform = $request->input('platform');
        $rating   = (float) $request->input('rating', 0);
        $page     = max(1, (int) $request->input('page', 1));
        $perPage  = max(1, min(40, (int) $request->input('per_page', 20)));

        // Mode katalog: tanpa pencarian maupun filter apa pun.
        // Katalog dilayani dari cache database dengan rotasi deterministik per periode.
        $isCatalogMode = $search === '' && empty($genre) && empty($platform) && $rating <= 0;

        if ($isCatalogMode) {
            $rotation = $this->catalogRotationService->resolve();
            $rotationIds = $rotation['ids'] ?? [];

            if (!empty($rotationIds)) {
                $catalogResponse = $this->buildCatalogResponse($rotationIds, $rotation, $page, $perPage);

                if ($catalogResponse !== null) {
                    return $catalogResponse;
                }
            }
        }

        // Kunci cache respons pencarian (Layer A - Cache Laravel dalam waktu singkat)
        $cacheKey = 'games_search_' . md5(json_encode([
            's' => $search,
            'g' => $genre,
            'p' => $platform,
            'r' => $rating,
            'page' => $page,
            'per_page' => $perPage,
        ]));

        if (Cache::has($cacheKey)) {
            $cachedData = Cache::get($cacheKey);
            return response()->json([
                'success' => true,
                'message' => 'Daftar game berhasil diambil (dari cache)',
                'data'    => $cachedData,
            ], 200);
        }

        // Resolusi parameter genre & platform ke rawg_id untuk pemanggilan RAWG
        $rawgGenreParam = null;
        if (!empty($genre)) {
            $genreObj = Genre::where('id', $genre)
                ->orWhere('rawg_id', $genre)
                ->orWhere('nama', $genre)
                ->first();
            $rawgGenreParam = $genreObj ? ($genreObj->rawg_id ?? $genreObj->id) : $genre;
        }

        $rawgPlatformParam = null;
        if (!empty($platform)) {
            $platformObj = Platform::where('id', $platform)
                ->orWhere('rawg_id', $platform)
                ->orWhere('nama', $platform)
                ->first();
            $rawgPlatformParam = $platformObj ? ($platformObj->rawg_id ?? $platformObj->id) : $platform;
        }

        // Panggil RAWG API
        $rawgParams = [
            'page'      => $page,
            'page_size' => $perPage,
        ];
        if (!empty($search)) {
            $rawgParams['search'] = $search;
        }
        if (!empty($rawgGenreParam)) {
            $rawgParams['genres'] = $rawgGenreParam;
        }
        if (!empty($rawgPlatformParam)) {
            $rawgParams['platforms'] = $rawgPlatformParam;
        }

        $rawgResponse = null;
        try {
            $rawgResponse = $this->rawgService->getGames($rawgParams);
        } catch (Throwable $e) {
            $rawgResponse = null;
        }

        // Jika RAWG berhasil memberikan data
        if ($rawgResponse && isset($rawgResponse['results'])) {
            $gamesList = [];

            foreach ($rawgResponse['results'] as $item) {
                $rawgId = (int) $item['id'];
                $itemRating = isset($item['rating']) ? (float) $item['rating'] : 0.0;

                // Terapkan filter rating minimum jika diminta
                if ($rating > 0 && $itemRating < $rating) {
                    continue;
                }

                $judul        = $item['name'] ?? 'Untitled Game';
                $coverUrl     = $item['background_image'] ?? null;
                $tanggalRilis = !empty($item['released']) ? $item['released'] : null;

                // Layer B: Simpan/Perbarui ke database lokal tabel games & pivot
                $game = Game::where('rawg_id', $rawgId)->first();
                $shouldRefresh = false;

                if (! $game) {
                    $game = new Game();
                    $game->rawg_id = $rawgId;
                    $shouldRefresh = true;
                } elseif (! $game->cached_at || Carbon::parse($game->cached_at)->addDays(7)->isPast()) {
                    $shouldRefresh = true;
                }

                if ($shouldRefresh) {
                    $game->judul         = $judul;
                    $game->cover_url     = $coverUrl;
                    $game->rating        = $itemRating;
                    $game->tanggal_rilis = $tanggalRilis;
                    $game->cached_at     = now();
                    $game->save();

                    // Simpan relasi genre
                    if (!empty($item['genres'])) {
                        $genreIds = [];
                        foreach ($item['genres'] as $g) {
                            $gModel = Genre::firstOrCreate(
                                ['rawg_id' => $g['id']],
                                ['nama' => $g['name']]
                            );
                            $genreIds[] = $gModel->id;
                        }
                        $game->genres()->sync($genreIds);
                    }

                    // Simpan relasi platform
                    if (!empty($item['platforms'])) {
                        $platformIds = [];
                        foreach ($item['platforms'] as $p) {
                            $plat = $p['platform'] ?? $p;
                            if (!empty($plat['id'])) {
                                $pModel = Platform::firstOrCreate(
                                    ['rawg_id' => $plat['id']],
                                    ['nama' => $plat['name']]
                                );
                                $platformIds[] = $pModel->id;
                            }
                        }
                        $game->platforms()->sync($platformIds);
                    }
                } else {
                    // Pastikan relasi genres dan platforms sudah dimuat
                    $game->loadMissing(['genres', 'platforms']);
                }

                $gamesList[] = $this->formatGameForCatalog($game);
            }

            $totalCount = $rawgResponse['count'] ?? count($gamesList);
            $lastPage = (int) ceil($totalCount / $perPage);

            $payload = [
                'games'      => $gamesList,
                'pagination' => [
                    'current_page' => $page,
                    'last_page'    => max(1, $lastPage),
                    'per_page'     => $perPage,
                    'total'        => $totalCount,
                ],
            ];

            // Simpan ke Cache Laravel selama 1 jam
            Cache::put($cacheKey, $payload, now()->addHour());

            return response()->json([
                'success' => true,
                'message' => 'Daftar game berhasil diambil',
                'data'    => $payload,
            ], 200);
        }

        // ── Fallback Database Lokal saat RAWG gagal dijangkau ──
        $query = Game::with(['genres', 'platforms']);

        if (!empty($search)) {
            $query->where('judul', 'like', "%{$search}%");
        }

        if (!empty($genre)) {
            $query->whereHas('genres', function ($q) use ($genre) {
                $q->where('genres.id', $genre)
                  ->orWhere('genres.rawg_id', $genre)
                  ->orWhere('genres.nama', 'like', "%{$genre}%");
            });
        }

        if (!empty($platform)) {
            $query->whereHas('platforms', function ($q) use ($platform) {
                $q->where('platforms.id', $platform)
                  ->orWhere('platforms.rawg_id', $platform)
                  ->orWhere('platforms.nama', 'like', "%{$platform}%");
            });
        }

        if ($rating > 0) {
            $query->where('rating', '>=', $rating);
        }

        $localPaginated = $query->paginate($perPage, ['*'], 'page', $page);

        if ($localPaginated->total() > 0) {
            $gamesList = [];
            foreach ($localPaginated->items() as $game) {
                $gamesList[] = $this->formatGameForCatalog($game);
            }

            return response()->json([
                'success' => true,
                'message' => 'Daftar game berhasil diambil dari database lokal',
                'data'    => [
                    'games'      => $gamesList,
                    'pagination' => [
                        'current_page' => $localPaginated->currentPage(),
                        'last_page'    => $localPaginated->lastPage(),
                        'per_page'     => $localPaginated->perPage(),
                        'total'        => $localPaginated->total(),
                    ],
                ],
            ], 200);
        }

        // Bila tidak ada di database dan RAWG gagal
        return response()->json([
            'success' => false,
            'message' => 'Layanan RAWG tidak dapat dijangkau dan tidak ada data game pada database lokal.',
            'data'    => null,
        ], 503);
    }

    /**
     * GET /api/games/{id}
     * Detail game: deskripsi, genre, platform, rating, tanggal rilis, dan status library pengguna
     */
    public function show(Request $request, $id): JsonResponse
    {
        // Cari game di database berdasarkan id (primary key) atau rawg_id
        $game = Game::with(['genres', 'platforms'])
            ->where('id', $id)
            ->orWhere('rawg_id', $id)
            ->first();

        $shouldFetchDetail = false;

        if (! $game) {
            $shouldFetchDetail = true;
        } elseif (empty($game->deskripsi) || ! $game->cached_at || Carbon::parse($game->cached_at)->addDays(7)->isPast()) {
            $shouldFetchDetail = true;
        }

        if ($shouldFetchDetail) {
            $rawgIdToFetch = $game ? $game->rawg_id : (int) $id;
            $rawgDetail = null;

            try {
                $rawgDetail = $this->rawgService->getGameDetail($rawgIdToFetch);
            } catch (Throwable $e) {
                $rawgDetail = null;
            }

            if ($rawgDetail && isset($rawgDetail['id'])) {
                if (! $game) {
                    $game = new Game();
                    $game->rawg_id = (int) $rawgDetail['id'];
                }

                $deskripsi = !empty($rawgDetail['description_raw'])
                    ? $rawgDetail['description_raw']
                    : strip_tags($rawgDetail['description'] ?? '');

                $game->judul         = $rawgDetail['name'] ?? $game->judul ?? 'Untitled Game';
                $game->cover_url     = $rawgDetail['background_image'] ?? $game->cover_url;
                $game->rating        = isset($rawgDetail['rating']) ? (float) $rawgDetail['rating'] : $game->rating;
                $game->deskripsi     = $deskripsi;
                $game->tanggal_rilis = !empty($rawgDetail['released']) ? $rawgDetail['released'] : $game->tanggal_rilis;
                $game->cached_at     = now();
                $game->save();

                // Sinkronisasi genre
                if (!empty($rawgDetail['genres'])) {
                    $genreIds = [];
                    foreach ($rawgDetail['genres'] as $g) {
                        $gModel = Genre::firstOrCreate(
                            ['rawg_id' => $g['id']],
                            ['nama' => $g['name']]
                        );
                        $genreIds[] = $gModel->id;
                    }
                    $game->genres()->sync($genreIds);
                }

                // Sinkronisasi platform
                if (!empty($rawgDetail['platforms'])) {
                    $platformIds = [];
                    foreach ($rawgDetail['platforms'] as $p) {
                        $plat = $p['platform'] ?? $p;
                        if (!empty($plat['id'])) {
                            $pModel = Platform::firstOrCreate(
                                ['rawg_id' => $plat['id']],
                                ['nama' => $plat['name']]
                            );
                            $platformIds[] = $pModel->id;
                        }
                    }
                    $game->platforms()->sync($platformIds);
                }

                $game->load(['genres', 'platforms']);
            }
        }

        // Jika game ditemukan (baik dari RAWG atau cache database)
        if ($game) {
            $genreNames = $game->genres->pluck('nama')->toArray();
            $platformNames = $game->platforms->pluck('nama')->toArray();

            $user = $request->user() ?? auth('sanctum')->user();
            $libraryEntry = null;
            $wishlistAlert = null;
            if ($user) {
                $libraryEntry = LibraryEntry::with(['game.genres', 'game.platforms'])
                    ->where('user_id', $user->id)
                    ->where('game_id', $game->id)
                    ->first();

                $wishlistAlert = WishlistAlert::where('user_id', $user->id)
                    ->where('game_id', $game->id)
                    ->first();
            }

            // On-demand price check jika belum punya history atau pengecekan terakhir > 6 jam
            $this->priceService->checkPricesOnDemand($game);

            // Ambil harga terkini per toko dari price_history
            $rate = (float) config('services.currency.usd_to_idr_rate', 16000);
            $latestPrices = PriceHistory::where('game_id', $game->id)
                ->whereIn('id', function ($query) use ($game) {
                    $query->selectRaw('MAX(id)')
                        ->from('price_history')
                        ->where('game_id', $game->id)
                        ->groupBy('toko');
                })
                ->orderBy('harga', 'asc')
                ->get();

            $formattedPrices = $latestPrices->map(function ($item) use ($rate) {
                return [
                    'toko'               => $item->toko,
                    'harga'              => (float) $item->harga,
                    'harga_idr_estimasi' => (int) round($item->harga * $rate),
                    'diskon_persen'      => (float) $item->diskon_persen,
                    'dicek_pada'         => $item->dicek_pada ? Carbon::parse($item->dicek_pada)->toIso8601String() : null,
                ];
            })->values()->toArray();

            $cheapest = $latestPrices->first();
            $hasPrices = $latestPrices->isNotEmpty();
            $priceStatus = $this->priceService->determinePriceStatus($game, $hasPrices);

            return response()->json([
                'success' => true,
                'message' => 'Detail game berhasil diambil',
                'data'    => [
                    'id'                          => $game->id,
                    'rawg_id'                     => $game->rawg_id,
                    'cheapshark_id'               => $game->cheapshark_id,
                    'judul'                       => $game->judul,
                    'cover_url'                   => $game->cover_url,
                    'rating'                      => (float) $game->rating,
                    'deskripsi'                   => $game->deskripsi ?? 'Deskripsi belum tersedia.',
                    'tanggal_rilis'               => $game->tanggal_rilis ? Carbon::parse($game->tanggal_rilis)->format('Y-m-d') : null,
                    'genre'                       => implode(', ', $genreNames),
                    'genres'                      => $genreNames,
                    'platform'                    => implode(', ', $platformNames),
                    'platforms'                   => $platformNames,
                    'cached_at'                   => $game->cached_at ? Carbon::parse($game->cached_at)->toIso8601String() : null,
                    'library_status'              => $libraryEntry?->status,
                    'library_entry'               => $libraryEntry ? new LibraryEntryResource($libraryEntry) : null,
                    'in_wishlist'                 => $wishlistAlert !== null,
                    'wishlist_status'             => $wishlistAlert ? ($wishlistAlert->aktif ? 'Aktif' : 'Nonaktif') : null,
                    'wishlist_alert'              => $wishlistAlert ? [
                        'id'                        => $wishlistAlert->id,
                        'harga_target'              => (float) $wishlistAlert->harga_target,
                        'harga_target_idr_estimasi' => (int) round($wishlistAlert->harga_target * $rate),
                        'aktif'                     => (bool) $wishlistAlert->aktif,
                    ] : null,
                    'price_status'                => $priceStatus,
                    'harga_tersedia'              => $hasPrices,
                    'status_harga'                => $hasPrices ? 'Harga tersedia' : 'Harga belum tersedia',
                    'harga_terendah'              => $cheapest ? (float) $cheapest->harga : null,
                    'harga_terendah_idr_estimasi' => $cheapest ? (int) round($cheapest->harga * $rate) : null,
                    'toko_termurah'               => $cheapest?->toko,
                    'kurs_usd_ke_idr_estimasi'    => $rate,
                    'harga_terkini'               => $formattedPrices,
                ],
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'Game tidak ditemukan atau layanan RAWG tidak dapat dijangkau.',
            'data'    => null,
        ], 404);
    }

    /**
     * GET /api/recommendations
     * Rekomendasi game serupa berdasarkan genre library pengguna.
     */
    public function recommendations(Request $request): JsonResponse
    {
        $user = $request->user();
        $cacheKey = 'user_recommendations_' . $user->id;

        if (Cache::has($cacheKey)) {
            return response()->json([
                'success' => true,
                'message' => 'Rekomendasi game berhasil diambil (dari cache)',
                'data'    => Cache::get($cacheKey),
            ], 200);
        }

        // 1. Hitung genre teratas (maksimal 3) dari library_entries pengguna lewat pivot game_genre
        // Status Dropped tidak dihitung.
        // Status Tamat atau Sedang Dimainkan mendapat bobot tambahan +1.
        // Rating pribadi tinggi (>= 8) mendapat bobot tambahan +1.
        $topGenres = DB::table('library_entries')
            ->join('game_genre', 'library_entries.game_id', '=', 'game_genre.game_id')
            ->join('genres', 'game_genre.genre_id', '=', 'genres.id')
            ->where('library_entries.user_id', $user->id)
            ->where('library_entries.status', '!=', 'Dropped')
            ->select(
                'genres.id as genre_id',
                'genres.nama as genre_nama',
                'genres.rawg_id as genre_rawg_id',
                DB::raw('SUM(1 + (CASE WHEN library_entries.status IN (\'Tamat\', \'Sedang Dimainkan\') THEN 1 ELSE 0 END) + (CASE WHEN library_entries.rating_pribadi >= 8 THEN 1 ELSE 0 END)) as total_weight')
            )
            ->groupBy('genres.id', 'genres.nama', 'genres.rawg_id')
            ->orderByDesc('total_weight')
            ->orderBy('genres.nama', 'asc')
            ->limit(3)
            ->get();

        if ($topGenres->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'Belum ada rekomendasi. Tambahkan game ke library Anda untuk mendapatkan rekomendasi.',
                'data'    => [],
            ], 200);
        }

        $topGenreIds = $topGenres->pluck('genre_id')->toArray();

        // Ambil seluruh game_id milik pengguna di library (semua status termasuk Wishlist)
        $userGameIds = LibraryEntry::where('user_id', $user->id)->pluck('game_id')->toArray();

        // 2. Ambil kandidat dari tabel games (cache database)
        $candidates = $this->getCandidatesForGenres($topGenreIds, $userGameIds);

        // 3. Bila kandidat dari cache kurang dari 10, lengkapi lewat RawgService untuk genre teratas
        if ($candidates->count() < 10) {
            $primaryGenre = $topGenres->first();
            $rawgGenreParam = $primaryGenre->genre_rawg_id ?? $primaryGenre->genre_id;

            try {
                $rawgResponse = $this->rawgService->getGames([
                    'genres'   => $rawgGenreParam,
                    'ordering' => '-rating',
                    'page'     => 1,
                    'page_size' => 20,
                ]);

                if ($rawgResponse && !empty($rawgResponse['results'])) {
                    foreach ($rawgResponse['results'] as $item) {
                        $this->syncRawgGame($item);
                    }
                    $candidates = $this->getCandidatesForGenres($topGenreIds, $userGameIds);
                }
            } catch (Throwable $e) {
                // Bila RAWG gagal dijangkau, kembalikan kandidat dari database saja tanpa galat
            }
        }

        // Batasi maksimal 10
        $finalCandidates = $candidates->take(10);

        // Format alasan singkat untuk tiap game
        $finalCandidates->each(function ($game) use ($topGenreIds) {
            $matchingGenreNames = $game->genres
                ->whereIn('id', $topGenreIds)
                ->pluck('nama')
                ->values()
                ->toArray();

            $game->alasan = $this->formatRecommendationReason($matchingGenreNames);
        });

        $resourceData = GameResource::collection($finalCandidates)->resolve();

        // Cache hasil rekomendasi per pengguna selama 1 jam
        Cache::put($cacheKey, $resourceData, now()->addHour());

        return response()->json([
            'success' => true,
            'message' => 'Rekomendasi game berhasil diambil',
            'data'    => $resourceData,
        ], 200);
    }

    /**
     * GET /api/games/{id}/similar
     * Game serupa untuk satu game berdasarkan kesamaan genre.
     */
    public function similar(Request $request, $id): JsonResponse
    {
        $game = Game::with(['genres', 'platforms'])
            ->where('id', $id)
            ->orWhere('rawg_id', $id)
            ->first();

        // Bila belum ada di DB, coba ambil dari RAWG
        if (! $game) {
            try {
                $rawgDetail = $this->rawgService->getGameDetail((int) $id);
                if ($rawgDetail && isset($rawgDetail['id'])) {
                    $game = $this->syncRawgGame($rawgDetail);
                }
            } catch (Throwable $e) {
                $game = null;
            }
        }

        if (! $game) {
            return response()->json([
                'success' => false,
                'message' => 'Game tidak ditemukan.',
                'data'    => null,
            ], 404);
        }

        $genreIds = $game->genres->pluck('id')->toArray();

        if (empty($genreIds)) {
            return response()->json([
                'success' => true,
                'message' => 'Game serupa berhasil diambil',
                'data'    => [],
            ], 200);
        }

        // Ambil kandidat dari data cache database (tidak termasuk game itu sendiri)
        $candidates = $this->getCandidatesForSimilar($game, $genreIds);

        // Lengkapi lewat RAWG hanya bila kurang dari 5 hasil
        if ($candidates->count() < 5) {
            $firstGenre = $game->genres->first();
            $rawgGenreParam = $firstGenre?->rawg_id ?? $firstGenre?->id;

            if ($rawgGenreParam) {
                try {
                    $rawgResponse = $this->rawgService->getGames([
                        'genres'   => $rawgGenreParam,
                        'ordering' => '-rating',
                        'page'     => 1,
                        'page_size' => 20,
                    ]);

                    if ($rawgResponse && !empty($rawgResponse['results'])) {
                        foreach ($rawgResponse['results'] as $item) {
                            $this->syncRawgGame($item);
                        }
                        $candidates = $this->getCandidatesForSimilar($game, $genreIds);
                    }
                } catch (Throwable $e) {
                    // RAWG gagal, kembalikan kandidat dari database saja tanpa galat
                }
            }
        }

        $finalCandidates = $candidates->take(10);
        $resourceData = GameResource::collection($finalCandidates)->resolve();

        return response()->json([
            'success' => true,
            'message' => 'Game serupa berhasil diambil',
            'data'    => $resourceData,
        ], 200);
    }

    /**
     * Ambil kandidat game berdasarkan genre tertentu, kecuali game yang sudah dimiliki pengguna
     */
    protected function getCandidatesForGenres(array $genreIds, array $excludeGameIds)
    {
        return Game::with(['genres', 'platforms'])
            ->whereHas('genres', function ($q) use ($genreIds) {
                $q->whereIn('genres.id', $genreIds);
            })
            ->when(!empty($excludeGameIds), function ($q) use ($excludeGameIds) {
                $q->whereNotIn('id', $excludeGameIds);
            })
            ->withCount(['genres as matching_genres_count' => function ($q) use ($genreIds) {
                $q->whereIn('genres.id', $genreIds);
            }])
            ->orderByDesc('matching_genres_count')
            ->orderByDesc('rating')
            ->get();
    }

    /**
     * Ambil kandidat game serupa berdasarkan genre, tidak termasuk game itu sendiri
     */
    protected function getCandidatesForSimilar(Game $game, array $genreIds)
    {
        return Game::with(['genres', 'platforms'])
            ->where('id', '!=', $game->id)
            ->when($game->rawg_id, fn($q) => $q->where('rawg_id', '!=', $game->rawg_id))
            ->whereHas('genres', function ($q) use ($genreIds) {
                $q->whereIn('genres.id', $genreIds);
            })
            ->withCount(['genres as matching_genres_count' => function ($q) use ($genreIds) {
                $q->whereIn('genres.id', $genreIds);
            }])
            ->orderByDesc('matching_genres_count')
            ->orderByDesc('rating')
            ->get();
    }

    /**
     * Format alasan singkat rekomendasi berdasarkan nama-nama genre yang cocok
     */
    protected function formatRecommendationReason(array $matchingGenreNames): string
    {
        if (empty($matchingGenreNames)) {
            return 'Rekomendasi game populer untukmu';
        }

        if (count($matchingGenreNames) === 1) {
            return 'Karena kamu suka ' . $matchingGenreNames[0];
        }

        if (count($matchingGenreNames) === 2) {
            return 'Karena kamu suka ' . $matchingGenreNames[0] . ' dan ' . $matchingGenreNames[1];
        }

        $last = array_pop($matchingGenreNames);
        return 'Karena kamu suka ' . implode(', ', $matchingGenreNames) . ' dan ' . $last;
    }

    /**
     * Sinkronisasi data game dari RAWG API ke tabel games & pivot.
     * Delegasi ke GameSyncService agar logika cache 7 hari dipakai bersama.
     */
    public function syncRawgGame(array $item): Game
    {
        return $this->gameSyncService->sync($item);
    }

    /**
     * Bangun respons katalog dari daftar ID rotasi.
     * Mengembalikan null bila tidak ada game yang bisa disajikan (agar pemanggil
     * dapat jatuh ke alur biasa).
     */
    protected function buildCatalogResponse(
        array $rotationIds,
        array $rotation,
        int $page,
        int $perPage
    ): ?JsonResponse {
        $total = count($rotationIds);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $lastPage));

        $slice = array_slice($rotationIds, ($page - 1) * $perPage, $perPage);

        if (empty($slice)) {
            return null;
        }

        $games = Game::with(['genres', 'platforms'])
            ->whereIn('id', $slice)
            ->get()
            ->keyBy('id');

        $gamesList = [];
        foreach ($slice as $id) {
            $game = $games->get($id);
            if ($game) {
                $gamesList[] = $this->formatGameForCatalog($game);
            }
        }

        if (empty($gamesList)) {
            return null;
        }

        $rotationDays = $rotation['rotation_days'] ?? $this->catalogRotationService->rotationDays();

        return response()->json([
            'success' => true,
            'message' => 'Katalog game berhasil diambil (rotasi ' . $rotationDays . ' hari)',
            'data'    => [
                'games'      => $gamesList,
                'pagination' => [
                    'current_page' => $page,
                    'last_page'    => $lastPage,
                    'per_page'     => $perPage,
                    'total'        => $total,
                ],
                'rotation'   => [
                    'bucket'           => $rotation['bucket'] ?? null,
                    'rotation_days'    => $rotationDays,
                    'highlight_genres' => $rotation['genres'] ?? [],
                    'rotate_at'        => $rotation['rotate_at'] ?? null,
                ],
            ],
        ], 200);
    }

    /**
     * Format satu game untuk daftar katalog (bentuk sama dengan hasil pencarian).
     */
    protected function formatGameForCatalog(Game $game): array
    {
        $genreNames = $game->genres->pluck('nama')->toArray();
        $platformNames = $game->platforms->pluck('nama')->toArray();

        return [
            'id'            => $game->id,
            'rawg_id'       => $game->rawg_id,
            'judul'         => $game->judul,
            'cover_url'     => $game->cover_url,
            'rating'        => (float) $game->rating,
            'genre'         => implode(', ', $genreNames),
            'genres'        => $genreNames,
            'platform'      => implode(', ', $platformNames),
            'platforms'     => $platformNames,
            'tanggal_rilis' => $game->tanggal_rilis ? Carbon::parse($game->tanggal_rilis)->format('Y-m-d') : null,
        ];
    }
}
