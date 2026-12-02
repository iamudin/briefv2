<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InstruksiPrioritas extends Model
{
    protected $table = 'instruksi_prioritas';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'batas_tanggap_at' => 'datetime',
            'ditanggapi_at' => 'datetime',
            'tuntas_at' => 'datetime',
        ];
    }

    public function arahan(): BelongsTo
    {
        return $this->belongsTo(Arahan::class);
    }

    public function tujuan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'tujuan_jabatan_id');
    }

    public function penanggap(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditanggapi_user_id');
    }

    public function tanggapTerlambat(): bool
    {
        return $this->ditanggapi_at
            ? $this->ditanggapi_at->gt($this->batas_tanggap_at)
            : now()->gt($this->batas_tanggap_at);
    }
}
