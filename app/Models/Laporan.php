<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Laporan extends Model
{
    protected $guarded = [];

    public const HASIL = ['tuntas' => 'Tuntas', 'sebagian' => 'Sebagian', 'kendala' => 'Ada kendala'];

    protected function casts(): array
    {
        return [
            'tanggal' => Tanggal::class,
            'dilaporkan_at' => 'datetime',
            'diverifikasi_at' => 'datetime',
            'dalam_radius' => 'boolean',
            'dinas_luar' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public function tugas(): BelongsTo
    {
        return $this->belongsTo(Tugas::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public function buktis(): HasMany
    {
        return $this->hasMany(LaporanBukti::class);
    }

    public function verifikatorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verifikator_user_id');
    }

    public function lokasiKerja(): BelongsTo
    {
        return $this->belongsTo(LokasiKerja::class);
    }

    public function lokasiTeks(): string
    {
        if ($this->dinas_luar) {
            return 'dinas luar'.($this->tujuan_dinas_luar ? ' ('.$this->tujuan_dinas_luar.')' : '');
        }
        if ($this->lat === null) {
            return 'lokasi tidak tersedia';
        }

        return $this->dalam_radius ? 'di '.($this->lokasiKerja?->nama ?? 'kantor') : 'luar area '.number_format(($this->jarak_m ?? 0) / 1000, 1, ',', '.').' km';
    }
}
