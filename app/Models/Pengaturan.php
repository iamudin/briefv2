<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Pengaturan extends Model
{
    protected $guarded = [];

    public const BAWAAN = [
        'jam.terbit_rutin' => ['06.30', 'Tugas rutin terbit otomatis', 'jam'],
        'jam.batas_kadis' => ['07.15', 'Batas arahan Kepala Dinas', 'jam'],
        'jam.batas_eselon3' => ['08.00', 'Batas arahan Eselon III / JF Madya', 'jam'],
        'jam.batas_eselon4' => ['08.30', 'Batas bagi tugas Eselon IV / Ketua Tim', 'jam'],
        'jam.batas_siap' => ['08.45', 'Batas SIAP staf', 'jam'],
        'jam.batas_laporan' => ['14.30', 'Batas laporan staf', 'jam'],
        'jam.batas_verifikasi' => ['15.00', 'Batas verifikasi & evaluasi harian', 'jam'],
        'menit.tanggap_prioritas' => ['30', 'Batas tanggap instruksi prioritas (menit)', 'aturan'],
        'menit.tanggap_siap' => ['30', 'Batas SIAP setelah tugas pertama dari atasan (menit)', 'aturan'],
        'aturan.maks_prioritas' => ['3', 'Maksimal instruksi prioritas per hari', 'aturan'],
        'aturan.retensi_koordinat_hari' => ['90', 'Masa simpan koordinat mentah (hari)', 'aturan'],
        'aturan.ulang_teguran' => ['2', 'Tidak patuh berulang per minggu sebelum teguran', 'aturan'],
        'aturan.ulang_dialog' => ['3', 'Tidak patuh berulang per bulan sebelum dialog kinerja', 'aturan'],
        'target.siap' => ['95', 'Target konfirmasi SIAP (%)', 'target'],
        'target.lapor' => ['90', 'Target pegawai melapor (%)', 'target'],
        'target.tuntas' => ['80', 'Target tugas tuntas tepat waktu (%)', 'target'],
        'target.arahan' => ['100', 'Target arahan berjenjang tepat waktu (%)', 'target'],
        'target.lokasi' => ['95', 'Target lokasi sesuai saat SIAP (%)', 'target'],
        'target.merata' => ['80', 'Target beban kerja merata (%)', 'target'],
        'target.bukti' => ['70', 'Target laporan berbukti (%)', 'target'],
        'target.inisiatif' => ['5', 'Target tugas inisiatif (%)', 'target'],
    ];

    public static function get(string $kunci, ?string $default = null): ?string
    {
        $all = Cache::rememberForever('pengaturan.all', fn () => static::pluck('nilai', 'kunci')->all());

        return $all[$kunci] ?? $default ?? (self::BAWAAN[$kunci][0] ?? null);
    }

    public static function set(string $kunci, ?string $nilai): void
    {
        $b = self::BAWAAN[$kunci] ?? [null, $kunci, 'umum'];
        static::updateOrCreate(['kunci' => $kunci], ['nilai' => $nilai, 'label' => $b[1], 'grup' => $b[2]]);
        Cache::forget('pengaturan.all');
    }

    public static function int(string $kunci): int
    {
        return (int) static::get($kunci);
    }
}
