<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Support\Akses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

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
        'dialihkan' => 'Diteruskan ke bawahan',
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

    public function induk(): BelongsTo
    {
        return $this->belongsTo(Tugas::class, 'induk_id');
    }

    /** Tugas turunan (diteruskan ke bawahan). */
    public function anak(): HasMany
    {
        return $this->hasMany(Tugas::class, 'induk_id');
    }

    public function instruksi(): BelongsTo
    {
        return $this->belongsTo(InstruksiPrioritas::class, 'instruksi_id');
    }

    public function laporans(): HasMany
    {
        return $this->hasMany(Laporan::class)->latest('dilaporkan_at');
    }

    public function laporanTerakhir(): HasOne
    {
        return $this->hasOne(Laporan::class)->latestOfMany('dilaporkan_at');
    }

    /** Tugas yang aktif (bukan dialihkan / batal, dan bukan inisiatif yang dulu ditolak atasan). */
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

    /**
     * Tugas yang diinstruksikan / diteruskan atasan kepada pemiliknya (pemicu tombol SIAP):
     * diberikan seseorang (bukan terbit otomatis dari tupoksi), bukan inisiatif sendiri,
     * dan bukan tugas tertunda yang terbawa dari hari sebelumnya.
     */
    public function scopePemicuSiap(Builder $q): Builder
    {
        return $q->whereNotNull('pemberi_user_id')->whereNull('dibawa_dari')
            ->where('sumber', '!=', 'inisiatif')->where('status', '!=', 'batal')
            ->where(fn ($w) => $w->whereNull('pemberi_jabatan_id')->orWhereNull('pic_jabatan_id')->orWhereColumn('pemberi_jabatan_id', '!=', 'pic_jabatan_id'));
    }

    /**
     * Rantai pelaksana dari tugas ini ke bawah: tugas → tugas yang diteruskan → … (untuk dipantau pemberi tugas).
     *
     * @return Collection<int, Tugas>
     */
    public function rantai(): Collection
    {
        $out = collect([$this]);
        $t = $this;
        for ($i = 0; $i < 6 && $t->status === 'dialihkan'; $i++) {
            $c = $t->anak->where('status', '!=', 'batal')->sortByDesc('id')->first();
            if (! $c) {
                break;
            }
            $out->push($c);
            $t = $c;
        }

        return $out;
    }

    /** Status singkat untuk pemantauan: [label, nada]. */
    public function statusPantau(): array
    {
        $l = $this->laporanTerakhir;

        return match ($this->status) {
            'dialihkan' => ['Diteruskan'.($this->selesai_at ? ' '.$this->selesai_at->format('H.i') : ''), 'navy'],
            'dilaporkan' => [($l?->asal_laporan_id ? 'Laporan bawahan diteruskan' : 'Dilaporkan').($l ? ' '.$l->dilaporkan_at->format('H.i') : '').' · menunggu verifikasi', 'gold'],
            'tuntas' => ['Tuntas'.($l?->asal_laporan_id ? ' (laporan diteruskan)' : ''), 'green'],
            'dikembalikan' => ['Dikembalikan', 'red'],
            'batal' => ['Dibatalkan', 'gray'],
            default => $l && $l->verifikasi === 'diterima' ? ['Dilaporkan · '.mb_strtolower(Laporan::HASIL[$l->status_hasil] ?? ''), 'navy'] : ['Belum ditindaklanjuti', 'gray'],
        };
    }

    /** Tugas inisiatif hanya berlaku (dapat dilaporkan) pada hari dibuat. */
    public function inisiatifLewat(): bool
    {
        return $this->sumber === 'inisiatif' && $this->tanggal->lt(today());
    }

    public function punyaLampiran(): bool
    {
        return filled($this->lampiran_path);
    }

    /**
     * Boleh melihat tugas (dan lampirannya): pemilik (staf via user, pejabat via jabatan),
     * pemberi (jabatan), atau pejabat/admin yang lingkup pantauannya mencakup jabatan PIC.
     */
    public function bolehDilihat(User $user, ?Jabatan $jabatan): bool
    {
        $id = fn ($v) => $v === null ? null : (int) $v;
        if ($id($this->pic_user_id) === $user->id || $id($this->pemberi_user_id) === $user->id) {
            return true;
        }
        if ($jabatan && ($id($this->pemberi_jabatan_id) === $jabatan->id || ($this->pic_user_id === null && $id($this->pic_jabatan_id) === $jabatan->id))) {
            return true;
        }
        if (! $jabatan?->isPejabat() && ! $user->isAdmin()) {
            return false;
        }
        $lingkup = Akses::lingkupJabatanIds();

        return $lingkup === null || in_array($id($this->pic_jabatan_id), array_map('intval', $lingkup), true);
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
