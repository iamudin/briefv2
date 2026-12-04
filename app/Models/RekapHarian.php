<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RekapHarian extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['tanggal' => Tanggal::class, 'siap' => 'boolean', 'siap_tepat' => 'boolean', 'siap_wajib' => 'boolean', 'patuh' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
