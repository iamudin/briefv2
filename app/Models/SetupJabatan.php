<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SetupJabatan extends Model
{
    protected $guarded = [];

    public const STATUS = [
        'draf' => 'Sedang diisi',
        'diajukan' => 'Menunggu persetujuan',
        'disetujui' => 'Disetujui',
        'ditolak' => 'Dikembalikan',
        'arsip' => 'Versi lama',
    ];

    public const LANGKAH = [
        1 => 'Profil jabatan',
        2 => 'Bawahan dan tim kerja',
        3 => 'Fungsi dan tugas rutin',
        4 => 'Target dan kaskade kinerja',
        5 => 'Jadwal dan pengganti',
        6 => 'Tinjau dan kirim',
    ];

    protected function casts(): array
    {
        return [
            'bawahan_ids' => 'array',
            'tim_kerja' => 'array',
            'auto_terbit' => 'boolean',
            'diajukan_at' => 'datetime',
            'disetujui_at' => 'datetime',
            'diingatkan_at' => 'datetime',
        ];
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public function butir(): HasMany
    {
        return $this->hasMany(ButirTugasRutin::class)->orderBy('urutan');
    }

    public function rhks(): HasMany
    {
        return $this->hasMany(Rhk::class);
    }

    public function plh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'plh_user_id');
    }

    public function pengisi(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diisi_oleh');
    }

    public function penyetujuJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'penyetuju_jabatan_id');
    }

    public function penyetujuUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penyetuju_user_id');
    }

    public function statusLabel(): string
    {
        return $this->status === 'draf'
            ? 'Sedang diisi · langkah '.$this->langkah.' dari 6'
            : self::STATUS[$this->status];
    }
}
