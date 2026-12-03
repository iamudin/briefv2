<?php

namespace App\Models;

use App\Models\Concerns\PunyaWhatsapp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Disposisi berjenjang surat masuk: Kadis → Eselon III → Eselon IV → staf. */
class DisposisiSurat extends Model
{
    use PunyaWhatsapp;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'harapan' => 'array',
            'dibaca_at' => 'datetime',
            'dibalas_at' => 'datetime',
            'diteruskan_at' => 'datetime',
            'selesai_at' => 'datetime',
        ];
    }

    /** Disposisi masuk: pejabat via jabatan aktif (definitif/Plh), staf via user. */
    public function scopeMasuk(Builder $q, User $user, ?Jabatan $jabatan): Builder
    {
        if ($jabatan && $jabatan->isPejabat()) {
            return $q->where('ke_jabatan_id', $jabatan->id)->whereNull('ke_user_id');
        }

        return $q->where('ke_user_id', $user->id);
    }

    public function surat(): BelongsTo
    {
        return $this->belongsTo(SuratMasuk::class, 'surat_masuk_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }

    public function dariJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'dari_jabatan_id');
    }

    public function dariUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dari_user_id');
    }

    public function keJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'ke_jabatan_id');
    }

    public function keUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ke_user_id');
    }

    public function ditindakUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditindak_user_id');
    }

    /** Nama penerima: staf → nama orang; pejabat → nama jabatan. */
    public function penerimaNama(): string
    {
        return $this->ke_user_id ? ($this->keUser?->name ?? '—') : ($this->keJabatan?->nama ?? '—');
    }

    /** Keterangan kedua penerima: staf → jabatannya; pejabat → pemegang saat ini. */
    public function penerimaKet(): string
    {
        if ($this->ke_user_id) {
            return $this->keJabatan?->nama ?? '';
        }

        return $this->keJabatan?->pemegang()?->name ?? 'Jabatan kosong';
    }

    public function statusLabel(): string
    {
        return match (true) {
            $this->selesai_at !== null => 'Selesai',
            $this->diteruskan_at !== null => 'Diteruskan',
            $this->dibalas_at !== null => 'Dibalas',
            $this->dibaca_at !== null => 'Dibaca',
            default => 'Belum dibaca',
        };
    }

    public function statusTone(): string
    {
        return match (true) {
            $this->selesai_at !== null => 'green',
            $this->diteruskan_at !== null, $this->dibalas_at !== null => 'navy',
            $this->dibaca_at !== null => 'gray',
            default => 'gold',
        };
    }
}
