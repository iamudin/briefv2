<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan berjenjang:
 *  - tujuan_jabatan_id: jabatan yang wajib memverifikasi (pemberi tugas / atasan langsung, s.d. Kepala Dinas);
 *  - asal_laporan_id: laporan bawahan yang diteruskan ke atasan setelah diterima;
 *  - pengantar: catatan penerus saat meneruskan laporan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laporans', function (Blueprint $table) {
            $table->foreignId('tujuan_jabatan_id')->nullable()->after('verifikasi')->constrained('jabatans')->nullOnDelete();
            $table->foreignId('asal_laporan_id')->nullable()->after('tujuan_jabatan_id')->constrained('laporans')->nullOnDelete();
            $table->text('pengantar')->nullable()->after('asal_laporan_id');
            $table->index(['tujuan_jabatan_id', 'verifikasi']);
        });

        // Laporan lama: verifikator = atasan langsung jabatan pelapor
        DB::update('update laporans set tujuan_jabatan_id = (select atasan_id from jabatans where jabatans.id = laporans.jabatan_id) where tujuan_jabatan_id is null');
    }

    public function down(): void
    {
        Schema::table('laporans', function (Blueprint $table) {
            $table->dropIndex(['tujuan_jabatan_id', 'verifikasi']);
            $table->dropConstrainedForeignId('asal_laporan_id');
            $table->dropConstrainedForeignId('tujuan_jabatan_id');
            $table->dropColumn('pengantar');
        });
    }
};
