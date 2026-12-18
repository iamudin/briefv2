<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Bukti laporan dipindah dari disk publik (storage/app/public, terbuka lewat /storage/...) ke disk privat
 * (storage/app/private). Setelah ini berkas hanya bisa dibuka lewat rute laporan.bukti yang memeriksa hak akses.
 * Aman diulang: berkas yang sudah dipindah dilewati. Berkas yang belum dipindah tetap terbaca (cadangan di LaporanBukti::disk()).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->pindah('public', 'local');
    }

    public function down(): void
    {
        $this->pindah('local', 'public');
    }

    protected function pindah(string $dari, string $ke): void
    {
        $asal = Storage::disk($dari);
        $tujuan = Storage::disk($ke);

        DB::table('laporan_buktis')->select('path')->orderBy('id')->chunk(500, function ($rows) use ($asal, $tujuan) {
            foreach ($rows as $r) {
                if (! $asal->exists($r->path)) {
                    continue;
                }
                if (! $tujuan->exists($r->path)) {
                    $stream = $asal->readStream($r->path);
                    $berhasil = $tujuan->writeStream($r->path, $stream);
                    is_resource($stream) && fclose($stream);
                    if (! $berhasil) {
                        continue; // biarkan di tempat asal; tetap terbaca lewat cadangan
                    }
                }
                $asal->delete($r->path);
            }
        });
    }
};
