<?php

namespace App\Models;

use App\Support\Akses;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public static function catat(string $aksi, ?Model $subjek = null, array $data = []): void
    {
        static::create([
            'user_id' => auth()->id(),
            'jabatan_id' => Akses::jabatan()?->id,
            'aksi' => $aksi,
            'subjek_type' => $subjek ? class_basename($subjek) : null,
            'subjek_id' => $subjek?->getKey(),
            'data' => $data ?: null,
            'ip' => request()?->ip(),
            'created_at' => now(),
        ]);
    }
}
