<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KelompokAnggota extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['hadir' => 'boolean'];
    }

    public function kelompok(): BelongsTo
    {
        return $this->belongsTo(KelompokPembinaan::class, 'kelompok_pembinaan_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
