<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class LaporanBukti extends Model
{
    protected $guarded = [];

    public function laporan(): BelongsTo
    {
        return $this->belongsTo(Laporan::class);
    }

    public function url(): string
    {
        return Storage::disk('public')->url($this->path);
    }

    public function isGambar(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }
}
