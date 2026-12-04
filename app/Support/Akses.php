<?php

namespace App\Support;

use App\Enums\Jenjang;
use App\Models\Jabatan;
use App\Models\User;

/**
 * Menentukan jabatan yang sedang dijalankan pengguna (definitif atau Plh)
 * beserta hak akses menu berdasarkan jenjang jabatan dan peran sistem.
 */
class Akses
{
    protected static ?Jabatan $cache = null;

    protected static ?int $cacheFor = null;

    public static function user(): ?User
    {
        return auth()->user();
    }

    /** Jabatan-jabatan yang boleh dijalankan pengguna: definitif + Plh aktif. */
    public static function jabatanTersedia(?User $user = null): array
    {
        $user ??= static::user();
        if (! $user) {
            return [];
        }
        $list = [];
        if ($user->jabatan) {
            $list[$user->jabatan->id] = $user->jabatan;
        }
        foreach (Jabatan::where('plh_user_id', $user->id)->get() as $j) {
            if ($j->plhAktif()) {
                $list[$j->id] = $j;
            }
        }

        return $list;
    }

    /** Jabatan aktif sesi ini. */
    public static function jabatan(): ?Jabatan
    {
        $user = static::user();
        if (! $user) {
            return null;
        }
        $pilih = (int) session('jabatan_aktif');
        $key = $user->id * 100000 + $pilih;
        if (static::$cacheFor === $key) {
            return static::$cache;
        }
        $tersedia = static::jabatanTersedia($user);
        $jab = $tersedia[$pilih] ?? ($user->jabatan ?? (array_values($tersedia)[0] ?? null));
        $jab?->loadMissing('unit', 'atasan');
        static::$cacheFor = $key;

        return static::$cache = $jab;
    }

    public static function reset(): void
    {
        static::$cache = null;
        static::$cacheFor = null;
    }

    public static function sebagaiPlh(): bool
    {
        $jab = static::jabatan();

        return $jab && static::user()?->jabatan_id !== $jab->id;
    }

    public static function jenjang(): ?Jenjang
    {
        return static::jabatan()?->jenjang;
    }

    public static function level(): int
    {
        return static::jenjang()?->level() ?? 9;
    }

    public static function isPejabat(): bool
    {
        return static::level() <= 3;
    }

    public static function isKadis(): bool
    {
        return static::jenjang() === Jenjang::Kadis;
    }

    public static function isSekretaris(): bool
    {
        return static::jabatan()?->kode === 'SEKRETARIS';
    }

    /** Pemeriksa hak akses per kemampuan (dipakai middleware & menu). */
    public static function boleh(string $kemampuan): bool
    {
        $user = static::user();
        if (! $user) {
            return false;
        }
        $lv = static::level();
        $jab = static::jabatan();

        return match ($kemampuan) {
            'pegawai' => (bool) $jab && $lv >= 2,                         // Hari Ini, SIAP, Tupoksi, Lapor
            'staf' => (bool) $jab && $lv === 4 && static::jenjang() !== Jenjang::Pendukung,
            'pendukung' => static::jenjang() === Jenjang::Pendukung,
            'arahan-kadis' => static::isKadis(),
            // Eselon III/JF Madya dan Eselon IV/Ketua Tim: bagi tugas pagi & verifikasi sore (fitur sama);
            // Kepala Dinas memverifikasi laporan instruksi prioritas & laporan yang diteruskan berjenjang
            'bagi-tugas' => in_array($lv, [2, 3], true),
            'verifikasi' => in_array($lv, [1, 2, 3], true),
            // Bebas tugas: bawahan Kadis mengajukan; pejabat memutus pengajuan bawahannya
            'bebas-tugas' => (bool) $jab,
            'setup' => in_array($lv, [2, 3], true),
            'persetujuan' => $lv <= 2,
            'progres-setup' => static::isKadis() || static::isSekretaris() || $user->isAdmin(),
            'dashboard' => $lv <= 2 || $user->isAdmin(),
            'dashboard-tim' => $lv === 3,
            'pantau' => $lv <= 3 || $user->isAdmin(),
            'kepatuhan', 'peta', 'pembinaan' => static::isKadis() || $user->isSuperAdmin(),
            // E-Arsip: pejabat selalu; staf hanya yang diberi akses E-Arsip / operator surat
            'earsip' => (bool) $jab && ($lv <= 3 || $user->punyaAksesEarsip()),
            'earsip-input' => $user->isOperatorSurat() && (bool) $user->jabatan?->atasan_id,
            'master' => $user->isAdmin(),
            'super' => $user->isSuperAdmin(),
            default => false,
        };
    }

    /** Lingkup jabatan yang boleh dipantau pengguna (null = seluruh kantor). */
    public static function lingkupJabatanIds(): ?array
    {
        if (static::isKadis() || static::user()?->isAdmin()) {
            return null;
        }
        $jab = static::jabatan();

        return $jab ? $jab->subtreeIds() : [];
    }
}
