<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Siap extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tanggal' => Tanggal::class,
            'waktu' => 'datetime',
            'dalam_radius' => 'boolean',
            'dinas_luar' => 'boolean',
            'terlambat' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    /**
     * Tombol SIAP muncul otomatis untuk semua bawahan Kepala Dinas (staf, pendukung, Eselon IV / Ketua Tim,
     * Eselon III / JF Madya) mulai jam buka SIAP pada hari kerja, tanpa menunggu tugas dari atasan.
     */
    public static function buka(?CarbonInterface $tanggal = null): CarbonInterface
    {
        return Jam::batas('buka_siap', $tanggal);
    }

    /** Batas SIAP tepat waktu; SIAP sesudahnya tetap dicatat sebagai terlambat. */
    public static function batas(?CarbonInterface $tanggal = null): CarbonInterface
    {
        return Jam::batas('batas_siap', $tanggal);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public function lokasiKerja(): BelongsTo
    {
        return $this->belongsTo(LokasiKerja::class);
    }

    public function statusLokasi(): string
    {
        if ($this->dinas_luar) {
            return 'dinas';
        }

        return $this->dalam_radius ? 'radius' : 'luar';
    }

    public function lokasiTeks(): string
    {
        return match ($this->statusLokasi()) {
            'dinas' => 'Dinas luar'.($this->tujuan_dinas_luar ? ' · '.$this->tujuan_dinas_luar : ''),
            'radius' => 'Di area '.($this->lokasiKerja?->nama ?? 'kantor').' · '.($this->jarak_m ?? 0).' m dari titik',
            default => $this->lat === null ? 'Lokasi tidak tersedia' : 'Luar area · '.number_format(($this->jarak_m ?? 0) / 1000, 1, ',', '.').' km dari kantor',
        };
    }
}
