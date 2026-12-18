<?php

namespace App\Models;

use App\Casts\Tanggal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Laporan extends Model
{
    protected $guarded = [];

    public const HASIL = ['tuntas' => 'Tuntas', 'sebagian' => 'Sebagian', 'kendala' => 'Ada kendala'];

    protected function casts(): array
    {
        return [
            'tanggal' => Tanggal::class,
            'dilaporkan_at' => 'datetime',
            'direvisi_at' => 'datetime',
            'diverifikasi_at' => 'datetime',
            'dalam_radius' => 'boolean',
            'dinas_luar' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    public function tugas(): BelongsTo
    {
        return $this->belongsTo(Tugas::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function jabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class);
    }

    /** Jabatan yang wajib memverifikasi laporan ini (melekat pada jabatan: terlihat Plh/pengganti). */
    public function tujuanJabatan(): BelongsTo
    {
        return $this->belongsTo(Jabatan::class, 'tujuan_jabatan_id');
    }

    /** Laporan bawahan yang diteruskan melalui laporan ini. */
    public function asal(): BelongsTo
    {
        return $this->belongsTo(Laporan::class, 'asal_laporan_id');
    }

    /** Laporan atasan yang meneruskan laporan ini ke jenjang berikutnya. */
    public function penerusan(): HasMany
    {
        return $this->hasMany(Laporan::class, 'asal_laporan_id')->latest('dilaporkan_at');
    }

    /** Laporan paling awal dalam rantai penerusan (pelapor asli, bukti asli). */
    public function akar(): self
    {
        $l = $this;
        for ($i = 0; $i < 6 && $l->asal_laporan_id; $i++) {
            $l = $l->asal;
        }

        return $l;
    }

    /** Laporan ini dibuat pemilik tugasnya (bukan penerusan informatif atas tugas orang lain)? */
    public function milikTugas(): bool
    {
        $t = $this->tugas;

        return $t->pic_user_id !== null ? (int) $t->pic_user_id === (int) $this->user_id : (int) $t->pic_jabatan_id === (int) $this->jabatan_id;
    }

    /** Sudah diteruskan ke atasan (dan tidak dikembalikan)? */
    public function sudahDiteruskan(): ?Laporan
    {
        return $this->penerusan->firstWhere(fn ($l) => $l->verifikasi !== 'dikembalikan');
    }

    /**
     * Pelapor (pemilik tugas: staf via user, pejabat via jabatan aktif) boleh merevisi laporannya
     * selama belum diverifikasi. Laporan penerusan dari bawahan tidak direvisi (diteruskan ulang).
     */
    public function bolehDirevisi(User $user, ?Jabatan $jabatan): bool
    {
        if ($this->verifikasi !== 'menunggu' || $this->asal_laporan_id) {
            return false;
        }
        $t = $this->tugas;

        return $t->pic_user_id !== null ? (int) $this->user_id === $user->id : ($jabatan && (int) $this->jabatan_id === $jabatan->id && (int) $t->pic_jabatan_id === $jabatan->id);
    }

    /**
     * Boleh melihat laporan (dan berkas buktinya)? Pelapor, verifikator, jabatan dalam rantai
     * penerusan laporan ini ke atas, serta siapa pun yang boleh melihat tugasnya (pemberi tugas,
     * pejabat dalam lingkupnya, Kepala Dinas, admin).
     */
    public function bolehDilihat(User $user, ?Jabatan $jabatan): bool
    {
        // Jabatan hanya berlaku untuk pejabat (data melekat pada jabatan); jabatan staf dipakai bersama banyak orang
        $jabatan = $jabatan?->isPejabat() ? $jabatan : null;
        $rantai = collect([$this]);
        for ($i = 0; $rantai->isNotEmpty() && $i < 6; $i++) {
            foreach ($rantai as $l) {
                if ((int) $l->user_id === $user->id || ($jabatan && in_array($jabatan->id, [(int) $l->jabatan_id, (int) $l->tujuan_jabatan_id], true))) {
                    return true;
                }
            }
            $rantai = self::whereIn('asal_laporan_id', $rantai->pluck('id'))->get(['id', 'user_id', 'jabatan_id', 'tujuan_jabatan_id']);
        }

        return $this->tugas?->bolehDilihat($user, $jabatan) ?? false;
    }

    public function buktis(): HasMany
    {
        return $this->hasMany(LaporanBukti::class);
    }

    public function verifikatorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verifikator_user_id');
    }

    public function lokasiKerja(): BelongsTo
    {
        return $this->belongsTo(LokasiKerja::class);
    }

    public function lokasiTeks(): string
    {
        if ($this->dinas_luar) {
            return 'dinas luar'.($this->tujuan_dinas_luar ? ' ('.$this->tujuan_dinas_luar.')' : '');
        }
        if ($this->lat === null) {
            return 'lokasi tidak tersedia';
        }

        return $this->dalam_radius ? 'di '.($this->lokasiKerja?->nama ?? 'kantor') : 'luar area '.number_format(($this->jarak_m ?? 0) / 1000, 1, ',', '.').' km';
    }
}
