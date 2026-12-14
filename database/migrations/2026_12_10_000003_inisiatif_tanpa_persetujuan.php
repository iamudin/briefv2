<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tugas inisiatif tidak lagi menunggu persetujuan atasan dan hanya berlaku pada hari dibuat.
 * Usulan yang masih menunggu: milik hari ini langsung aktif; hari sebelumnya ditutup tanpa dinilai.
 */
return new class extends Migration
{
    public function up(): void
    {
        $menunggu = fn () => DB::table('tugas')->where('sumber', 'inisiatif')->where('status_inisiatif', 'menunggu');
        $menunggu()->where('tanggal', '<', today()->toDateString())->update(['status_inisiatif' => null, 'status' => 'batal']);
        $menunggu()->update(['status_inisiatif' => null]);
    }

    public function down(): void
    {
        // Tidak dikembalikan: status "menunggu" tidak lagi punya layar persetujuan
    }
};
