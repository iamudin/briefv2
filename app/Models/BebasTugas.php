<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Pengajuan bebas tugas (cuti / izin / sakit) seorang pegawai kepada atasan langsungnya.
 * Setelah disetujui, pada rentang tanggalnya pegawai tidak menerima instruksi harian
 * dan tidak dinilai (rekap harian, mingguan, bulanan).
 */
class BebasTugas extends Model
{
    protected $table = 'bebas_tugas';

    protected $guarded = [];

    public const JENIS = ['cuti' => 'Cuti', 'izin' => 'Izin', 'sakit' => 'Sakit'];

    public const STATUS = [
        'menunggu' => ['Menunggu persetujuan', 'gold'],
        'disetujui' => ['Disetujui', 'green'],
        'ditolak' => ['Ditolak', 'red'],
        'dibatalkan' => ['Dibatalkan', 'gray'],
    ];

    /** @var array<string, Collection> cache user_id yang bebas tugas per tanggal (per request) */
    protected static array $cachePada = [];

    protected function casts(): array
    {
        return [
            'mulai' => Tanggal::class,
            'sampai' => Tanggal::class,
            'diputus_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public function atasanJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'atasan_jabatan_id');
    }

    public function pemutus(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diputus_user_id');
    }

    public function scopeDisetujui(Builder $q): Builder
    {
        return $q->where('status', 'disetujui');
    }

    /** Pengajuan yang rentangnya mencakup tanggal tertentu. */
    public function scopePada(Builder $q, CarbonInterface|string $tanggal): Builder
    {
        $d = is_string($tanggal) ? $tanggal : $tanggal->toDateString();

        return $q->where('mulai', '<=', $d)->where('sampai', '>=', $d);
    }

    /** Pengajuan yang rentangnya beririsan dengan [mulai, sampai]. */
    public function scopeBeririsan(Builder $q, string $mulai, string $sampai): Builder
    {
        return $q->where('mulai', '<=', $sampai)->where('sampai', '>=', $mulai);
    }

    /** user_id yang bebas tugas (disetujui) pada tanggal tertentu. */
    public static function userIdsPada(CarbonInterface|string|null $tanggal = null): Collection
    {
        $d = $tanggal === null ? today()->toDateString() : (is_string($tanggal) ? $tanggal : $tanggal->toDateString());

        return static::$cachePada[$d] ??= static::disetujui()->pada($d)->pluck('user_id')->unique()->values();
    }

    /** Bebas tugas yang berlaku untuk pengguna pada tanggal tertentu. */
    public static function untuk(User|int $user, CarbonInterface|string|null $tanggal = null): ?self
    {
        $id = $user instanceof User ? $user->id : $user;
        if (! static::userIdsPada($tanggal)->contains($id)) {
            return null;
        }

        return static::disetujui()->pada($tanggal ?? today())->where('user_id', $id)->latest('sampai')->first();
    }

    public static function lupakanCache(): void
    {
        static::$cachePada = [];
    }

    protected static function booted(): void
    {
        static::saved(fn () => static::lupakanCache());
        static::deleted(fn () => static::lupakanCache());
    }

    public function jenisLabel(): string
    {
        return self::JENIS[$this->jenis] ?? ucfirst($this->jenis);
    }

    public function statusLabel(): string
    {
        return self::STATUS[$this->status][0] ?? $this->status;
    }

    public function statusTone(): string
    {
        return self::STATUS[$this->status][1] ?? 'gray';
    }

    /** "3–5 Des 2026 · 3 hari kerja" */
    public function rentangTeks(): string
    {
        $a = $this->mulai;
        $b = $this->sampai;
        $teks = $a->isSameDay($b) ? $a->translatedFormat('j M Y')
            : ($a->isSameMonth($b) ? $a->format('j').'–'.$b->translatedFormat('j M Y') : $a->translatedFormat('j M').' – '.$b->translatedFormat('j M Y'));

        return $teks.' · '.$this->hariKerja().' hari kerja';
    }

    public function hariKerja(): int
    {
        $n = 0;
        for ($d = $this->mulai; $d->lte($this->sampai); $d = $d->addDay()) {
            $n += Jam::hariKerja($d) ? 1 : 0;
        }

        return $n;
    }

    public function isGambar(): bool
    {
        return str_starts_with((string) $this->bukti_mime, 'image/');
    }
}
