<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PesanPendukung extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['tanggal' => Tanggal::class];
    }

    public function pengirimJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pengirim_jabatan_id');
    }
}
