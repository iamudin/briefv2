<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Enums\Jenjang;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Siap extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'tanggal' => Tanggal::class,
            'waktu' => 'datetime',
            'dalam_radius' => 'boolean',
            'dinas_luar' => 'boolean',
            'terlambat' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    /**
     * Eselon IV / Ketua Tim dan staf: tombol SIAP baru muncul setelah atasan
     * menginstruksikan / meneruskan tugas pertama hari itu. Jenjang lain (Eselon III,
     * tim pendukung lewat Checklist) tetap SIAP tanpa menunggu tugas.
     */
    public static function perluTugas(?Jabatan $jabatan): bool
    {
        return in_array($jabatan?->jenjang, [Jenjang::Eselon4, Jenjang::JfMuda, Jenjang::Staf], true);
    }

    /** Tugas pertama dari atasan (pemicu SIAP) milik pengguna pada tanggal tertentu. */
    public static function tugasPemicu(User $user, ?Jabatan $jabatan, ?CarbonInterface $tanggal = null): ?Tugas
    {
        return Tugas::milik($user, $jabatan)->pemicuSiap()
            ->where('tanggal', ($tanggal ?? today())->toDateString())
            ->with('pemberiJabatan')->orderBy('created_at')->orderBy('id')->first();
    }

    /**
     * Batas SIAP: jam batas SIAP, atau bila tugas pertama baru datang mendekati/lewat batas itu,
     * N menit (Jam & Target → "Batas SIAP setelah tugas pertama") sejak tugas pertama diterima.
     */
    public static function batasUntuk(?CarbonInterface $tugasPertamaAt, ?CarbonInterface $tanggal = null): CarbonInterface
    {
        $batas = Jam::batas('batas_siap', $tanggal);
        if (! $tugasPertamaAt || $tugasPertamaAt->toDateString() !== $batas->toDateString()) {
            return $batas;
        }
        $relatif = $tugasPertamaAt->copy()->addMinutes(Pengaturan::int('menit.tanggap_siap'));

        return $relatif->gt($batas) ? $relatif : $batas;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    public function lokasiKerja(): BelongsTo
    {
        return $this->belongsTo(LokasiKerja::class);
    }

    public function statusLokasi(): string
    {
        if ($this->dinas_luar) {
            return 'dinas';
        }

        return $this->dalam_radius ? 'radius' : 'luar';
    }

    public function lokasiTeks(): string
    {
        return match ($this->statusLokasi()) {
            'dinas' => 'Dinas luar'.($this->tujuan_dinas_luar ? ' · '.$this->tujuan_dinas_luar : ''),
            'radius' => 'Di area '.($this->lokasiKerja?->nama ?? 'kantor').' · '.($this->jarak_m ?? 0).' m dari titik',
            default => $this->lat === null ? 'Lokasi tidak tersedia' : 'Luar area · '.number_format(($this->jarak_m ?? 0) / 1000, 1, ',', '.').' km dari kantor',
        };
    }
}
