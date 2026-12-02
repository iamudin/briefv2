<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KelompokPembinaan extends Model
{
    protected $guarded = [];

    public const KATEGORI = [
        'siap' => 'Tidak menekan SIAP',
        'lapor' => 'SIAP, tetapi tidak melapor',
        'area' => 'Luar area tanpa izin',
    ];

    protected function casts(): array
    {
        return ['tanggal' => Tanggal::class, 'jadwal_at' => 'datetime'];
    }

    public function anggota(): HasMany
    {
        return $this->hasMany(KelompokAnggota::class);
    }

    public function pembuatJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pembuat_jabatan_id');
    }
}
