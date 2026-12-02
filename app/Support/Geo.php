<?php

namespace App\Support;

use App\Models\LokasiKerja;

class Geo
{
    public static function jarak(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $r = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return (int) round($r * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    /**
     * Cocokkan koordinat dengan lokasi kerja terdekat.
     *
     * @return array{lokasi_kerja_id:?int, jarak_m:?int, dalam_radius:bool}
     */
    public static function cek(?float $lat, ?float $lng): array
    {
        if ($lat === null || $lng === null) {
            return ['lokasi_kerja_id' => null, 'jarak_m' => null, 'dalam_radius' => false];
        }
        $best = null;
        foreach (LokasiKerja::where('aktif', true)->get() as $l) {
            $d = static::jarak($lat, $lng, $l->lat, $l->lng);
            if (! $best || $d - $l->radius_m < $best[1] - $best[0]->radius_m) {
                $best = [$l, $d];
            }
        }
        if (! $best) {
            return ['lokasi_kerja_id' => null, 'jarak_m' => null, 'dalam_radius' => false];
        }

        return ['lokasi_kerja_id' => $best[0]->id, 'jarak_m' => $best[1], 'dalam_radius' => $best[1] <= $best[0]->radius_m];
    }
}
