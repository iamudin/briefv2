<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revisi jadwal berjenjang (2026-12-15):
 * - arahan dapat dikirim otomatis (Kepala Dinas lupa → arahan umum otomatis; Eselon III / IV bebas tugas
 *   atau lewat batas → arahan atasan diteruskan otomatis ke bawahan);
 * - jam batas baru. Hanya nilai yang masih sama dengan bawaan lama yang diganti; jam yang sudah
 *   disesuaikan admin dibiarkan.
 */
return new class extends Migration
{
    /** kunci => [bawaan lama, nilai baru] */
    private const JAM = [
        'jam.batas_kadis' => ['07.15', '07.20'],
        'jam.batas_eselon3' => ['08.00', '07.45'],
        'jam.batas_eselon4' => ['08.30', '08.15'],
        'jam.batas_siap' => ['08.45', '08.00'],
        'jam.batas_laporan' => ['14.30', '15.00'],
        'jam.batas_verifikasi' => ['15.00', '16.30'],
    ];

    public function up(): void
    {
        Schema::table('arahans', function (Blueprint $table) {
            $table->boolean('otomatis')->default(false)->after('terlambat');
        });

        foreach (self::JAM as $kunci => [$lama, $baru]) {
            DB::table('pengaturans')->where('kunci', $kunci)->where('nilai', $lama)->update(['nilai' => $baru, 'updated_at' => now()]);
        }
        // Batas SIAP relatif terhadap tugas pertama tidak dipakai lagi
        DB::table('pengaturans')->where('kunci', 'menit.tanggap_siap')->delete();
        Cache::forget('pengaturan.all');
    }

    public function down(): void
    {
        Schema::table('arahans', function (Blueprint $table) {
            $table->dropColumn('otomatis');
        });

        foreach (self::JAM as $kunci => [$lama, $baru]) {
            DB::table('pengaturans')->where('kunci', $kunci)->where('nilai', $baru)->update(['nilai' => $lama, 'updated_at' => now()]);
        }
        Cache::forget('pengaturan.all');
    }
};
