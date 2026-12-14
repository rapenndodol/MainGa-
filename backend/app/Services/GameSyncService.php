<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Genre;
use App\Models\Platform;
use Carbon\Carbon;

class GameSyncService
{
    /**
     * Simpan atau perbarui data game dari respons RAWG ke tabel games beserta relasinya.
     * Menghormati aturan cache 7 hari: data yang masih segar tidak diambil ulang.
     */
    public function sync(array $item): Game
    {
        $rawgId = (int) $item['id'];
        $itemRating = isset($item['rating']) ? (float) $item['rating'] : 0.0;
        $judul = $item['name'] ?? 'Untitled Game';
        $coverUrl = $item['background_image'] ?? null;
        $tanggalRilis = !empty($item['released']) ? $item['released'] : null;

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
            $game->judul = $judul;
            $game->cover_url = $coverUrl;
            $game->rating = $itemRating;
            $game->tanggal_rilis = $tanggalRilis;
            $game->cached_at = now();

            if (!empty($item['description_raw'])) {
                $game->deskripsi = $item['description_raw'];
            } elseif (!empty($item['description'])) {
                $game->deskripsi = strip_tags($item['description']);
            }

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
        }

        $game->loadMissing(['genres', 'platforms']);

        return $game;
    }
}
