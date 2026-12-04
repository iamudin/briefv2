<?php

namespace App\Models;

use App\Services\WhatsAppService;
use App\Support\Akses;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Notifikasi extends Model
{
    protected $guarded = [];

    /** Sementara tidak diteruskan ke WhatsApp (dipakai bila pengirim sudah mengirim WA sendiri). */
    protected static bool $tanpaWa = false;

    /**
     * Setiap notifikasi BRIEF juga dikirim ke WhatsApp penerimanya (bila gateway aktif & kategorinya
     * tidak dimatikan). Kegagalan WA tidak pernah menggagalkan aksi pengguna.
     */
    protected static function booted(): void
    {
        static::created(function (self $n) {
            if (! static::$tanpaWa) {
                rescue(fn () => app(WhatsAppService::class)->cerminNotifikasi($n), report: true);
            }
        });
    }

    /** Jalankan tanpa meneruskan notifikasi yang dibuat ke WhatsApp. */
    public static function tanpaWa(callable $fn): mixed
    {
        $lama = static::$tanpaWa;
        static::$tanpaWa = true;
        try {
            return $fn();
        } finally {
            static::$tanpaWa = $lama;
        }
    }

    protected function casts(): array
    {
        return ['dibaca_at' => 'datetime'];
    }

    /** Notifikasi milik pengguna aktif: pejabat via jabatan, staf via user. */
    public function scopeMilikSaya(Builder $q): Builder
    {
        $jab = Akses::jabatan();

        return $q->where(function ($w) use ($jab) {
            $w->where('user_id', auth()->id());
            if ($jab && $jab->isPejabat()) {
                $w->orWhere('jabatan_id', $jab->id);
            }
        });
    }

    public static function kirim(?Jabatan $jabatan, ?User $user, string $judul, ?string $isi = null, ?string $url = null, string $jenis = 'info'): self
    {
        // Pejabat -> ke jabatan (agar terbaca pejabat berikutnya); staf -> ke user
        if ($jabatan && $jabatan->isPejabat()) {
            return static::create(['jabatan_id' => $jabatan->id, 'judul' => $judul, 'isi' => $isi, 'url' => $url, 'jenis' => $jenis]);
        }

        return static::create(['user_id' => $user?->id, 'judul' => $judul, 'isi' => $isi, 'url' => $url, 'jenis' => $jenis]);
    }
}
