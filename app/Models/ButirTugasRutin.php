<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Butir tupoksi (tugas rutin) sebuah jabatan. Dikelola admin di Master Data → Tupoksi dan berlaku
 * untuk semua pemegang jabatan pelaksananya (pic_jabatan_id).
 */
class ButirTugasRutin extends Model
{
    protected $guarded = [];

    protected $attributes = ['status' => 'aktif'];

    /** aktif = berlaku; nonaktif = disimpan tetapi belum berlaku; arsip = dihapus admin / versi lama (riwayat tugas tetap menautnya). */
    public const STATUS = ['aktif' => 'Aktif', 'nonaktif' => 'Nonaktif', 'arsip' => 'Arsip'];

    public const FREKUENSI = [
        'harian' => 'Harian',
        'mingguan' => 'Mingguan',
        'bulanan' => 'Bulanan',
        'kondisional' => 'Kondisional',
    ];

    public function scopeAktif(Builder $q): Builder
    {
        return $q->where('status', 'aktif');
    }

    /** Jabatan pelaksana butir ini. */
    public function pic(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'pic_jabatan_id');
    }

    public function frekuensiLabel(): string
    {
        $hari = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat'];

        return match ($this->frekuensi) {
            'mingguan' => 'Mingguan · '.($hari[$this->hari ?? 1] ?? 'Senin'),
            'bulanan' => 'Bulanan · tgl '.($this->hari ?? 1),
            default => self::FREKUENSI[$this->frekuensi] ?? $this->frekuensi,
        };
    }

    /** Apakah butir ini terbit pada tanggal tertentu. */
    public function terbitPada(CarbonInterface $tgl): bool
    {
        return match ($this->frekuensi) {
            'harian' => true,
            'mingguan' => $tgl->dayOfWeekIso === ($this->hari ?: 1),
            'bulanan' => $tgl->day === ($this->hari ?: 1)
                || ($tgl->isMonday() && in_array($this->hari ?: 1, [$tgl->copy()->subDay()->day, $tgl->copy()->subDays(2)->day])),
            default => false,
        };
    }
}
