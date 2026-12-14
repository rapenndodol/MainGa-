<?php

namespace App\Console\Commands;

use App\Services\CatalogRotationService;
use Illuminate\Console\Command;

class RotateCatalog extends Command
{
    /**
     * Nama dan signature command.
     */
    protected $signature = 'catalog:rotate {--force : Bangun ulang rotasi katalog periode berjalan}';

    /**
     * Deskripsi command.
     */
    protected $description = 'Menyiapkan rotasi katalog game sesuai periode (default 4 hari)';

    public function handle(CatalogRotationService $rotationService): int
    {
        $this->info('Menyiapkan rotasi katalog game...');

        $rotation = $rotationService->resolve((bool) $this->option('force'));

        $this->info('Bucket rotasi       : ' . $rotation['bucket']);
        $this->info('Panjang periode     : ' . $rotation['rotation_days'] . ' hari');
        $this->info('Genre sorotan       : ' . (empty($rotation['genres']) ? '-' : implode(', ', $rotation['genres'])));
        $this->info('Jumlah game rotasi  : ' . count($rotation['ids']));
        $this->info('Rotasi berikutnya   : ' . $rotation['rotate_at']);

        if (empty($rotation['ids'])) {
            $this->warn('Daftar rotasi masih kosong. Pastikan cache database berisi game atau RAWG API dapat dijangkau.');
        }

        return Command::SUCCESS;
    }
}
