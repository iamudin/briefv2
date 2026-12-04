<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Services\WhatsAppService;
use App\Support\Akses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PesanLangsung extends Model
{
    protected $guarded = [];

    public const JENIS = [
        'teguran' => 'Teguran',
        'arahan' => 'Arahan',
        'dialog' => 'Dialog kinerja',
        'undangan' => 'Undangan pembinaan',
    ];

    protected function casts(): array
    {
        return ['tenggat' => Tanggal::class, 'dibaca_at' => 'datetime', 'selesai_at' => 'datetime'];
    }

    /** Pesan langsung juga dikirim ke WhatsApp penerima & tembusan dengan isi lengkap. */
    protected static function booted(): void
    {
        static::created(fn (self $p) => rescue(fn () => app(WhatsAppService::class)->cerminPesan($p), report: true));
    }

    public function pengirimJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pengirim_jabatan_id');
    }

    public function pengirimUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pengirim_user_id');
    }

    public function penerimaJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'penerima_jabatan_id');
    }

    public function penerimaUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penerima_user_id');
    }

    public function tembusan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'tembusan_jabatan_id');
    }

    /** Pesan masuk pengguna aktif (termasuk tembusan & yang ditujukan ke jabatannya). */
    public function scopeMasuk(Builder $q): Builder
    {
        $jab = Akses::jabatan();

        return $q->where(function ($w) use ($jab) {
            $w->where('penerima_user_id', auth()->id());
            if ($jab && $jab->isPejabat()) {
                $w->orWhere('penerima_jabatan_id', $jab->id)->orWhere('tembusan_jabatan_id', $jab->id);
            }
        });
    }

    public function penerimaNama(): string
    {
        return $this->penerima_user_id ? ($this->penerimaUser?->name ?? '-') : ($this->penerimaJabatan?->nama ?? '-');
    }
}
