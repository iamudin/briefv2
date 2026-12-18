<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/** Berkas bukti laporan: disimpan di disk privat dan hanya dibuka lewat rute yang memeriksa hak akses (seperti E-Arsip). */
class LaporanBukti extends Model
{
    public const DISK = 'local';

    /** Disk lama (sebelum bukti dipindah ke disk privat) — hanya dibaca sebagai cadangan. */
    public const DISK_LAMA = 'public';

    protected $guarded = [];

    public function laporan(): BelongsTo
    {
        return $this->belongsTo(Laporan::class);
    }

    /** Pratinjau (inline). Relatif terhadap host permintaan agar jalan di https Herd maupun http LAN. */
    public function url(): string
    {
        return route('laporan.bukti', $this, false);
    }

    public function urlUnduh(): string
    {
        return route('laporan.bukti', ['bukti' => $this, 'unduh' => 1], false);
    }

    /** Disk tempat berkas berada: privat, atau disk publik lama bila belum dipindahkan. */
    public function disk(): ?FilesystemAdapter
    {
        foreach ([self::DISK, self::DISK_LAMA] as $nama) {
            if (Storage::disk($nama)->exists($this->path)) {
                return Storage::disk($nama);
            }
        }

        return null;
    }

    /** Hapus berkas dari disk privat maupun disk lama. */
    public static function hapusBerkas(array $paths): void
    {
        if ($paths) {
            Storage::disk(self::DISK)->delete($paths);
            Storage::disk(self::DISK_LAMA)->delete($paths);
        }
    }

    public function isGambar(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }
}
