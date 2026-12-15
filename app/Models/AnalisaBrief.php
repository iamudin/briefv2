<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Hasil analisa AI (Claude) satu huruf Nilai BRIEF untuk satu minggu & lingkup. */
class AnalisaBrief extends Model
{
    protected $guarded = [];

    /** Analisa dianggap macet bila masih "proses" lebih lama dari ini (menit). */
    public const BATAS_PROSES_MENIT = 5;

    protected function casts(): array
    {
        return [
            'minggu' => Tanggal::class,
            'sampai' => Tanggal::class,
            'agenda_tanggal' => Tanggal::class,
            'penyebab' => 'array',
            'upaya' => 'array',
            'data' => 'array',
            'diminta_at' => 'datetime',
            'selesai_at' => 'datetime',
        ];
    }

    public function peminta(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diminta_oleh');
    }

    public function sedangProses(): bool
    {
        return $this->status === 'proses' && $this->diminta_at?->gt(now()->subMinutes(self::BATAS_PROSES_MENIT));
    }

    public function punyaHasil(): bool
    {
        return filled($this->kesimpulan);
    }

    /** Lingkup kunci: seluruh kantor, atau jabatan pemilik lingkup (Eselon III melihat bidangnya). */
    public static function kunciLingkup(?array $lingkupJabatanIds, ?int $jabatanId): string
    {
        return $lingkupJabatanIds === null ? 'kantor' : 'jabatan:'.$jabatanId;
    }
}
