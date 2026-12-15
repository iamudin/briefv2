<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Arahan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tanggal' => Tanggal::class,
            'dikirim_at' => 'datetime',
            'diperbarui_at' => 'datetime',
            'batas_at' => 'datetime',
            'terlambat' => 'boolean',
            'otomatis' => 'boolean',
        ];
    }

    public function pengirimJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pengirim_jabatan_id');
    }

    public function pengirimUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pengirim_user_id');
    }

    public function induk(): BelongsTo
    {
        return $this->belongsTo(Arahan::class, 'induk_id');
    }

    public function instruksi(): HasMany
    {
        return $this->hasMany(InstruksiPrioritas::class);
    }

    public function tugas(): HasMany
    {
        return $this->hasMany(Tugas::class);
    }
}
