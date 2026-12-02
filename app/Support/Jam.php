<?php

namespace App\Support;

use App\Models\Pengaturan;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

/** Utilitas jam batas berjenjang (format "HH.MM" ala dinas). */
class Jam
{
    public static function batas(string $nama, ?CarbonInterface $tanggal = null): CarbonInterface
    {
        return static::pada(Pengaturan::get('jam.'.$nama) ?? '08.00', $tanggal);
    }

    public static function pada(string $jam, ?CarbonInterface $tanggal = null): CarbonInterface
    {
        [$h, $m] = array_map('intval', preg_split('/[.:]/', $jam) + [0, 0]);

        return Date::parse(($tanggal ?? now())->toDateString())->setTime($h, $m);
    }

    public static function teks(string $nama): string
    {
        return Pengaturan::get('jam.'.$nama) ?? '';
    }

    public static function fmt(?CarbonInterface $t): string
    {
        return $t ? $t->format('H.i') : '—';
    }

    /** Batas arahan sesuai tingkat (kadis/eselon3/eselon4). */
    public static function batasArahan(string $tingkat, ?CarbonInterface $tanggal = null): CarbonInterface
    {
        return static::batas('batas_'.$tingkat, $tanggal);
    }

    /** Sisa waktu yang ramah dibaca, mis. "sisa 15 mnt" atau "lewat 6 mnt". */
    public static function sisa(CarbonInterface $batas): string
    {
        $menit = (int) round(now()->diffInMinutes($batas, false));
        if ($menit >= 0) {
            return $menit >= 60 ? 'sisa '.intdiv($menit, 60).' j '.($menit % 60).' mnt' : 'sisa '.$menit.' mnt';
        }
        $menit = abs($menit);

        return $menit >= 60 ? 'lewat '.intdiv($menit, 60).' j '.($menit % 60).' mnt' : 'lewat '.$menit.' mnt';
    }

    public static function hariKerja(CarbonInterface $t): bool
    {
        return ! $t->isWeekend();
    }

    /** Tanggal ramah: "Selasa, 24 November 2026". */
    public static function tanggal(?CarbonInterface $t = null): string
    {
        return ($t ?? now())->locale('id')->translatedFormat('l, j F Y');
    }

    public static function salam(): string
    {
        $h = now()->hour;

        return match (true) {
            $h < 11 => 'Selamat pagi',
            $h < 15 => 'Selamat siang',
            $h < 18 => 'Selamat sore',
            default => 'Selamat malam',
        };
    }
}
