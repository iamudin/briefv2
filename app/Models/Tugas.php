<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Tugas extends Model
{
    protected $table = 'tugas';

    protected $guarded = [];

    public const SUMBER = [
        'rutin' => ['Tupoksi', 'bg-green-50 text-green-800', '#E3F2EA'],
        'atasan' => ['Dari atasan', 'bg-navy-50 text-navy-900', '#DCE5F2'],
        'prioritas' => ['Prioritas Kadis', 'bg-red-50 text-red-700', '#FDECEA'],
        'inisiatif' => ['Inisiatif', 'bg-gold-50 text-gold-800', '#FBF3DC'],
    ];

    public const STATUS = [
        'baru' => 'Belum dilaporkan',
        'dilaporkan' => 'Menunggu verifikasi',
        'tuntas' => 'Tuntas',
        'dikembalikan' => 'Dikembalikan',
        'dialihkan' => 'Dialihkan',
        'batal' => 'Dibatalkan',
    ];

    protected function casts(): array
    {
        return [
            'tanggal' => Tanggal::class,
            'dibawa_dari' => Tanggal::class,
            'selesai_at' => 'datetime',
            'tepat_waktu' => 'boolean',
        ];
    }

    public function picUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_user_id');
    }

    public function picJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pic_jabatan_id');
    }

    public function pemberiJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pemberi_jabatan_id');
    }

    public function arahan(): BelongsTo
    {
        return $this->belongsTo(Arahan::class);
    }

    public function butir(): BelongsTo
    {
        return $this->belongsTo(ButirTugasRutin::class, 'butir_rutin_id');
    }

    public function laporans(): HasMany
    {
        return $this->hasMany(Laporan::class)->latest('dilaporkan_at');
    }

    public function laporanTerakhir(): HasOne
    {
        return $this->hasOne(Laporan::class)->latestOfMany('dilaporkan_at');
    }

    /** Tugas yang aktif (bukan menunggu persetujuan / ditolak / dialihkan / batal). */
    public function scopeAktif(Builder $q): Builder
    {
        return $q->whereNotIn('status', ['dialihkan', 'batal'])
            ->where(fn ($w) => $w->whereNull('status_inisiatif')->orWhere('status_inisiatif', 'disetujui'));
    }

    /** Tugas milik pengguna: staf via user, pejabat via jabatan. */
    public function scopeMilik(Builder $q, User $user, ?Jabatan $jabatan): Builder
    {
        if ($jabatan && $jabatan->isPejabat()) {
            return $q->where('pic_jabatan_id', $jabatan->id)->whereNull('pic_user_id');
        }

        return $q->where('pic_user_id', $user->id);
    }

    public function sumberLabel(): string
    {
        return self::SUMBER[$this->sumber][0] ?? $this->sumber;
    }

    public function sumberClass(): string
    {
        return self::SUMBER[$this->sumber][1] ?? '';
    }

    public function isSelesai(): bool
    {
        return in_array($this->status, ['dilaporkan', 'tuntas']);
    }

    public function picNama(): string
    {
        return $this->pic_user_id ? ($this->picUser?->name ?? '-') : ($this->picJabatan?->nama ?? '-');
    }
}
