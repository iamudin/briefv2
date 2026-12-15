<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Pengaturan extends Model
{
    protected $guarded = [];

    public const BAWAAN = [
        'jam.terbit_rutin' => ['06.30', 'Tugas rutin terbit otomatis', 'jam'],
        'jam.buka_siap' => ['07.20', 'Tombol SIAP mulai muncul (semua pegawai)', 'jam'],
        'jam.batas_kadis' => ['07.20', 'Arahan Kepala Dinas (belum dikirim → arahan otomatis)', 'jam'],
        'jam.batas_eselon3' => ['07.45', 'Batas beri tugas Eselon III / JF Madya', 'jam'],
        'jam.batas_siap' => ['08.00', 'Batas SIAP', 'jam'],
        'jam.batas_eselon4' => ['08.15', 'Batas beri tugas Eselon IV / Ketua Tim', 'jam'],
        'jam.batas_laporan' => ['15.00', 'Batas laporan staf', 'jam'],
        'jam.batas_laporan_eselon4' => ['15.30', 'Batas laporan Eselon IV / Ketua Tim', 'jam'],
        'jam.batas_laporan_eselon3' => ['16.00', 'Batas laporan Eselon III / JF Madya', 'jam'],
        'jam.batas_verifikasi' => ['16.30', 'Batas verifikasi & evaluasi harian', 'jam'],
        'menit.tanggap_prioritas' => ['30', 'Batas tanggap instruksi prioritas (menit)', 'aturan'],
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
        'teks.arahan_otomatis' => ['Selamat pagi. Laksanakan tugas sesuai tupoksi dan rencana kerja masing-masing, tekan SIAP tepat waktu, dan laporkan hasil kerja beserta buktinya sebelum batas laporan.', 'Arahan umum otomatis: dikirim atas nama Kepala Dinas bila sampai jam arahan Kepala Dinas belum ada arahan', 'teks'],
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
