<?php

namespace App\Models;

use App\Casts\Tanggal;
use App\Enums\Jenjang;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;

class Jabatan extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'jenjang' => Jenjang::class,
            'aktif' => 'boolean',
            'plh_mulai' => Tanggal::class,
            'plh_sampai' => Tanggal::class,
        ];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function atasan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'atasan_id');
    }

    public function bawahan(): HasMany
    {
        return $this->hasMany(Jabatan::class, 'atasan_id')->orderBy('urutan');
    }

    /** Pegawai yang memegang jabatan ini (pejabat: 1 orang; staf: bisa banyak). */
    public function pegawai(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function plh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'plh_user_id');
    }

    public function setups(): HasMany
    {
        return $this->hasMany(SetupJabatan::class)->orderByDesc('versi');
    }

    /** Setup yang berlaku (versi terbaru yang disetujui). */
    public function setupAktif(): HasOne
    {
        return $this->hasOne(SetupJabatan::class)->where('status', 'disetujui')->latestOfMany('versi');
    }

    public function riwayat(): HasMany
    {
        return $this->hasMany(RiwayatJabatan::class)->orderByDesc('mulai');
    }

    public function isPejabat(): bool
    {
        return $this->jenjang->isPejabat();
    }

    /** Pemegang definitif yang aktif. */
    public function pemegang(): ?User
    {
        return $this->pegawai->firstWhere('aktif', true);
    }

    public function plhAktif(): bool
    {
        if (! $this->plh_user_id) {
            return false;
        }
        $today = now()->toDateString();

        return (! $this->plh_mulai || $this->plh_mulai->toDateString() <= $today)
            && (! $this->plh_sampai || $this->plh_sampai->toDateString() >= $today);
    }

    /** Nama singkat untuk tampilan ringkas. */
    public function getLabelAttribute(): string
    {
        return $this->nama;
    }

    /** Semua staf (user) yang berada langsung di bawah jabatan ini. */
    public function stafLangsung(): Collection
    {
        $ids = $this->bawahan()->get()->filter(fn ($j) => ! $j->isPejabat())->pluck('id');

        return User::whereIn('jabatan_id', $ids)->where('aktif', true)->with('jabatan')->orderBy('name')->get();
    }

    /** Jabatan pejabat langsung di bawah. */
    public function pejabatBawahan(): Collection
    {
        return $this->bawahan()->get()->filter(fn ($j) => $j->isPejabat())->values();
    }

    /** Pemegang yang sedang menjalankan jabatan hari ini: Plh aktif bila ada, selain itu definitif. */
    public function pelaksana(): ?User
    {
        return $this->plhAktif() ? $this->plh : $this->pemegang();
    }

    /** Jabatan pejabat ini sedang kosong karena pemegangnya bebas tugas (dan tidak ada Plh)? */
    public function bebasTugasHariIni(): ?BebasTugas
    {
        if ($this->plhAktif()) {
            return null;
        }
        $p = $this->pemegang();

        return $p ? BebasTugas::untuk($p) : null;
    }

    /** @return array<int> id jabatan ini dan seluruh turunannya */
    public function subtreeIds(): array
    {
        $ids = [$this->id];
        $frontier = [$this->id];
        while ($frontier) {
            $next = Jabatan::whereIn('atasan_id', $frontier)->pluck('id')->all();
            $ids = array_merge($ids, $next);
            $frontier = $next;
        }

        return $ids;
    }
}
