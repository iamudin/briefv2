<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Log pesan WhatsApp yang dikirim lewat WA gateway. */
class WhatsappPesan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['terkirim_at' => 'datetime', 'jadwal_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function statusLabel(): string
    {
        return ['terkirim' => 'WA terkirim', 'gagal' => 'WA gagal', 'dilewati' => 'WA tidak dikirim', 'ditahan' => 'WA ditahan'][$this->status] ?? 'WA antre';
    }

    /** Nada chip x-brief.status. */
    public function statusTone(): string
    {
        return ['terkirim' => 'green', 'gagal' => 'red', 'dilewati' => 'gray', 'ditahan' => 'red'][$this->status] ?? 'gold';
    }
}
