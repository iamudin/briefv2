<?php

namespace App\Services;

use App\Enums\Jenjang;
use App\Models\AuditLog;
use App\Models\DisposisiSurat;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\SuratMasuk;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Alur E-Arsip surat masuk (diadopsi dari newbrief, disesuaikan struktur jabatan BRIEF):
 *  1. Operator Surat — staf yang diberi peran operator_surat — menginput surat masuk.
 *  2. Atasan langsung operator (mis. Kasubbag Umum) memaraf & meneruskan ke Kepala Dinas.
 *  3. Kepala Dinas mendisposisi ke bawahan langsung dengan "harapan" + catatan.
 *  4. Penerima membaca, membalas, meneruskan ke bawahan langsungnya, lalu menandai selesai.
 *
 * Disposisi ke pejabat melekat pada jabatan (terbaca pejabat pengganti/Plh);
 * disposisi ke staf melekat pada user. Staf hanya dapat menerima disposisi bila diberi akses E-Arsip.
 * $jab selalu jabatan yang sedang dijalankan (Akses::jabatan(): definitif atau Plh).
 */
class EArsipService
{
    public function __construct(private WhatsAppService $wa) {}

    /* ------------------------------------------------------------------
     | Peran & otorisasi
     * ------------------------------------------------------------------ */

    /** Operator yang menginput surat, atau rekan operator pada jabatan yang sama. */
    public static function isOperatorPemilik(User $user, SuratMasuk $surat): bool
    {
        return $user->isOperatorSurat()
            && ($surat->operator_user_id === $user->id || ($user->jabatan_id && $surat->operator_jabatan_id === $user->jabatan_id));
    }

    public static function isVerifikator(?Jabatan $jab, SuratMasuk $surat): bool
    {
        return $jab !== null && $surat->verifikator_jabatan_id !== null && $jab->id === $surat->verifikator_jabatan_id;
    }

    public static function isKadis(?Jabatan $jab): bool
    {
        return $jab?->jenjang === Jenjang::Kadis;
    }

    public static function isPenerima(User $user, ?Jabatan $jab, DisposisiSurat $d): bool
    {
        if ($d->ke_user_id) {
            return $d->ke_user_id === $user->id;
        }

        return $jab !== null && $jab->isPejabat() && $d->ke_jabatan_id === $jab->id;
    }

    public static function disposisiSaya(User $user, ?Jabatan $jab, SuratMasuk $surat): ?DisposisiSurat
    {
        return DisposisiSurat::masuk($user, $jab)->where('surat_masuk_id', $surat->id)->latest('id')->first();
    }

    public static function bolehLihat(User $user, ?Jabatan $jab, SuratMasuk $surat): bool
    {
        if (self::isOperatorPemilik($user, $surat) || self::isVerifikator($jab, $surat) || self::isKadis($jab)) {
            return true;
        }
        if (DisposisiSurat::masuk($user, $jab)->where('surat_masuk_id', $surat->id)->exists()) {
            return true;
        }

        // Atasan dari penerima disposisi ikut memantau.
        return $jab !== null && $jab->isPejabat()
            && $surat->disposisi()->whereIn('ke_jabatan_id', $jab->subtreeIds())->exists();
    }

    public static function bolehUbah(User $user, ?Jabatan $jab, SuratMasuk $surat): bool
    {
        return $surat->paraf_at === null && (self::isOperatorPemilik($user, $surat) || self::isVerifikator($jab, $surat));
    }

    private function izinkan(bool $boleh): void
    {
        if (! $boleh) {
            throw new AuthorizationException('Anda tidak berhak melakukan aksi ini.');
        }
    }

    /** Jumlah pekerjaan E-Arsip yang menunggu pengguna (badge menu). */
    public static function tertunda(User $user, ?Jabatan $jab): int
    {
        if (! $jab) {
            return 0;
        }
        $n = SuratMasuk::where('verifikator_jabatan_id', $jab->id)->whereNull('paraf_at')->count();
        if (self::isKadis($jab)) {
            $n += SuratMasuk::whereNotNull('paraf_at')->whereNull('disposisi_at')->count();
        }

        return $n + DisposisiSurat::masuk($user, $jab)->whereNull('selesai_at')->count();
    }

    /**
     * Calon penerima disposisi/terusan: pejabat bawahan langsung (melekat jabatan)
     * dan staf langsung yang punya akses E-Arsip (melekat user).
     *
     * @return Collection<string, array{key:string, jabatan:Jabatan, user:?User, nama:string, ket:string}>
     */
    public static function opsiPenerima(?Jabatan $jab): Collection
    {
        if (! $jab || ! $jab->isPejabat()) {
            return collect();
        }
        $pejabat = $jab->pejabatBawahan()->load('pegawai', 'plh')->map(fn (Jabatan $j) => [
            'key' => 'j'.$j->id, 'jabatan' => $j, 'user' => null, 'nama' => $j->nama,
            'ket' => $j->pemegang()?->name ?? ($j->plhAktif() ? 'Plh '.$j->plh?->name : 'Jabatan kosong'),
        ]);
        $staf = $jab->stafLangsung()->filter(fn (User $u) => $u->punyaAksesEarsip())->map(fn (User $u) => [
            'key' => 'u'.$u->id, 'jabatan' => $u->jabatan, 'user' => $u, 'nama' => $u->name, 'ket' => $u->jabatan->nama,
        ]);

        return $pejabat->toBase()->concat($staf->toBase())->keyBy('key');
    }

    /** Jumlah staf langsung yang tidak tampil sebagai calon penerima karena belum diberi akses E-Arsip. */
    public static function stafTanpaAkses(?Jabatan $jab): int
    {
        return $jab && $jab->isPejabat() ? $jab->stafLangsung()->reject(fn (User $u) => $u->punyaAksesEarsip())->count() : 0;
    }

    /* ------------------------------------------------------------------
     | 1. Input surat (Operator Surat)
     * ------------------------------------------------------------------ */

    public static function noAgendaBerikut(?int $tahun = null): string
    {
        $tahun ??= (int) now()->year;
        $maks = SuratMasuk::where('no_agenda', 'like', "%/SM/{$tahun}")->pluck('no_agenda')
            ->map(fn ($n) => (int) strtok($n, '/'))->max() ?? 0;

        return str_pad((string) ($maks + 1), 3, '0', STR_PAD_LEFT)."/SM/{$tahun}";
    }

    /** @param array{nomor_surat:string, tanggal_surat:string, tanggal_terima:string, pengirim:string, perihal:string, sifat:string} $data */
    public function simpan(User $user, array $data, UploadedFile $file): SuratMasuk
    {
        $jabOperator = $user->jabatan?->loadMissing('atasan.pegawai');
        $this->izinkan($user->isOperatorSurat() && $jabOperator?->atasan_id !== null);

        $surat = DB::transaction(fn () => SuratMasuk::create([
            ...$data,
            'no_agenda' => self::noAgendaBerikut(),
            'file_path' => $file->store('surat/'.now()->format('Y/m'), 'local'),
            'file_nama' => $file->getClientOriginalName(),
            'operator_user_id' => $user->id,
            'operator_jabatan_id' => $jabOperator->id,
            'verifikator_jabatan_id' => $jabOperator->atasan_id,
        ]));

        $atasan = $jabOperator->atasan;
        // WA khusus dikirim di bawah; notifikasi ini tidak dicerminkan agar tidak ganda
        Notifikasi::tanpaWa(fn () => Notifikasi::kirim($atasan, $atasan->pemegang(), 'Surat masuk perlu paraf',
            "No. Agenda {$surat->no_agenda} · {$surat->pengirim} · ".str($surat->perihal)->limit(100), route('arsip.show', $surat), 'surat'));
        $this->wa->kirimKe($atasan, $atasan->isPejabat() ? null : $atasan->pemegang(), 'Surat masuk perlu paraf',
            "No. Agenda {$surat->no_agenda} · {$surat->sifatLabel()}\nDari: {$surat->pengirim}\nNo. surat: {$surat->nomor_surat}\nPerihal: ".str($surat->perihal)->limit(120),
            route('arsip.show', $surat), 'arsip_paraf', $surat);
        AuditLog::catat('input_surat', $surat, ['no_agenda' => $surat->no_agenda]);

        return $surat;
    }

    public function ubah(User $user, ?Jabatan $jab, SuratMasuk $surat, array $data, ?UploadedFile $file = null): void
    {
        $this->izinkan(self::bolehUbah($user, $jab, $surat));

        if ($file) {
            Storage::disk('local')->delete($surat->file_path);
            $data['file_path'] = $file->store('surat/'.now()->format('Y/m'), 'local');
            $data['file_nama'] = $file->getClientOriginalName();
        }

        $surat->update($data);
        AuditLog::catat('ubah_surat', $surat);
    }

    public function hapus(User $user, ?Jabatan $jab, SuratMasuk $surat): void
    {
        $this->izinkan(self::bolehUbah($user, $jab, $surat));
        Storage::disk('local')->delete($surat->file_path);
        AuditLog::catat('hapus_surat', $surat, ['no_agenda' => $surat->no_agenda]);
        $surat->delete();
    }

    /* ------------------------------------------------------------------
     | 2. Paraf & teruskan ke Kepala Dinas
     * ------------------------------------------------------------------ */

    public function paraf(User $user, ?Jabatan $jab, SuratMasuk $surat, ?string $catatan = null): void
    {
        $this->izinkan(self::isVerifikator($jab, $surat) && $surat->paraf_at === null);

        $kadis = Jabatan::where('jenjang', Jenjang::Kadis->value)->where('aktif', true)->first();
        if (! $kadis) {
            throw ValidationException::withMessages(['paraf' => 'Jabatan Kepala Dinas belum ada di struktur.']);
        }

        $surat->update(['paraf_at' => now(), 'paraf_user_id' => $user->id, 'catatan_paraf' => $catatan, 'kadis_jabatan_id' => $kadis->id]);

        // WA khusus dikirim di bawah; notifikasi ini tidak dicerminkan agar tidak ganda
        Notifikasi::tanpaWa(fn () => Notifikasi::kirim($kadis, null, 'Surat masuk untuk didisposisi',
            "Diparaf {$user->name} · No. Agenda {$surat->no_agenda} · {$surat->sifatLabel()} · {$surat->pengirim}", route('arsip.show', $surat), 'surat'));
        $this->wa->kirimKe($kadis, null, 'Surat masuk untuk didisposisi',
            "Diparaf {$user->name}\nNo. Agenda {$surat->no_agenda} · {$surat->sifatLabel()}\nDari: {$surat->pengirim}\nPerihal: ".str($surat->perihal)->limit(120),
            route('arsip.show', $surat), 'arsip_kadis', $surat);
        Notifikasi::kirim(null, $surat->operator, 'Surat diparaf', "No. {$surat->nomor_surat} diteruskan ke Kepala Dinas.", route('arsip.show', $surat), 'surat');
        AuditLog::catat('paraf_surat', $surat);
    }

    /* ------------------------------------------------------------------
     | 3. Disposisi Kepala Dinas
     * ------------------------------------------------------------------ */

    /**
     * @param  array<int, string>  $kunci  kunci opsiPenerima (j{id} / u{id})
     * @param  array<int, string>  $harapan
     */
    public function disposisi(User $user, ?Jabatan $jab, SuratMasuk $surat, array $kunci, array $harapan, ?string $catatan = null): void
    {
        $this->izinkan(self::isKadis($jab) && $surat->paraf_at !== null && $surat->disposisi_at === null);

        $target = self::opsiPenerima($jab)->only($kunci);
        if ($target->isEmpty()) {
            throw ValidationException::withMessages(['target' => 'Pilih minimal satu penerima disposisi.']);
        }
        $harapan = $this->bersihkan($harapan);

        $dibuat = DB::transaction(function () use ($user, $jab, $surat, $target, $harapan, $catatan) {
            $surat->update([
                'disposisi_at' => now(), 'disposisi_user_id' => $user->id, 'harapan' => $harapan,
                'catatan_disposisi' => $catatan, 'kadis_jabatan_id' => $jab->id,
            ]);

            return $target->values()->map(fn ($t) => $surat->disposisi()->create([
                'dari_jabatan_id' => $jab->id, 'dari_user_id' => $user->id,
                'ke_jabatan_id' => $t['jabatan']->id, 'ke_user_id' => $t['user']?->id,
                'harapan' => $harapan, 'catatan' => $catatan,
            ]));
        });

        $this->beriTahuPenerima($dibuat, $surat, $user);
        AuditLog::catat('disposisi_surat', $surat, ['penerima' => $target->keys()->all()]);
    }

    /** Kadis memperbarui disposisi selama belum ada penerima yang meneruskan ke bawahan. */
    public function batalDisposisi(User $user, ?Jabatan $jab, SuratMasuk $surat): void
    {
        $this->izinkan(self::isKadis($jab) && $surat->disposisi_at !== null);

        if ($surat->disposisi()->whereNotNull('parent_id')->exists()) {
            throw ValidationException::withMessages(['batal' => 'Disposisi sudah diteruskan ke bawahan, tidak dapat diperbarui.']);
        }

        DB::transaction(function () use ($surat) {
            $surat->disposisi()->delete();
            $surat->update(['disposisi_at' => null, 'disposisi_user_id' => null, 'harapan' => null, 'catatan_disposisi' => null]);
        });
        AuditLog::catat('batal_disposisi_surat', $surat);
    }

    /* ------------------------------------------------------------------
     | 4. Tindak lanjut penerima disposisi
     * ------------------------------------------------------------------ */

    public function tandaiDibaca(User $user, ?Jabatan $jab, SuratMasuk $surat): void
    {
        DisposisiSurat::masuk($user, $jab)->where('surat_masuk_id', $surat->id)->whereNull('dibaca_at')->update(['dibaca_at' => now()]);
    }

    public function balas(User $user, ?Jabatan $jab, DisposisiSurat $d, string $balasan): void
    {
        $this->izinkan(self::isPenerima($user, $jab, $d));

        $d->update(['balasan' => $balasan, 'dibalas_at' => now(), 'dibaca_at' => $d->dibaca_at ?? now(), 'ditindak_user_id' => $user->id]);

        Notifikasi::kirim($d->dariJabatan, $d->dariUser, 'Balasan disposisi', $user->name.': '.str($balasan)->limit(100), route('arsip.show', $d->surat_masuk_id), 'surat');
    }

    /** @param array<int, string> $kunci */
    public function teruskan(User $user, ?Jabatan $jab, DisposisiSurat $d, array $kunci, ?string $catatan = null, array $harapan = []): void
    {
        $this->izinkan(self::isPenerima($user, $jab, $d) && $jab?->isPejabat());

        $sudah = $d->children()->get()->map(fn (DisposisiSurat $c) => $c->ke_user_id ? 'u'.$c->ke_user_id : 'j'.$c->ke_jabatan_id)->all();
        $target = self::opsiPenerima($jab)->only($kunci)->except($sudah);
        if ($target->isEmpty()) {
            throw ValidationException::withMessages(['terusan' => 'Pilih minimal satu bawahan yang belum menerima disposisi ini.']);
        }
        $harapan = $this->bersihkan($harapan);

        $dibuat = DB::transaction(function () use ($user, $jab, $d, $target, $catatan, $harapan) {
            $d->update(['diteruskan_at' => now(), 'dibaca_at' => $d->dibaca_at ?? now(), 'ditindak_user_id' => $user->id]);

            return $target->values()->map(fn ($t) => $d->children()->create([
                'surat_masuk_id' => $d->surat_masuk_id,
                'dari_jabatan_id' => $jab->id, 'dari_user_id' => $user->id,
                'ke_jabatan_id' => $t['jabatan']->id, 'ke_user_id' => $t['user']?->id,
                'harapan' => $harapan ?: null, 'catatan' => $catatan,
            ]));
        });

        $this->beriTahuPenerima($dibuat, $d->surat, $user);
        AuditLog::catat('teruskan_disposisi_surat', $d->surat, ['penerima' => $target->keys()->all()]);
    }

    public function selesai(User $user, ?Jabatan $jab, DisposisiSurat $d, bool $selesai = true): void
    {
        $this->izinkan(self::isPenerima($user, $jab, $d));
        $d->update(['selesai_at' => $selesai ? now() : null, 'dibaca_at' => $d->dibaca_at ?? now(), 'ditindak_user_id' => $user->id]);
    }

    /* ------------------------------------------------------------------ */

    /** @param array<int, string> $harapan */
    private function bersihkan(array $harapan): array
    {
        return collect($harapan)->map(fn ($e) => trim((string) $e))->filter()->unique()->values()->all();
    }

    /** @param Collection<int, DisposisiSurat> $daftar */
    private function beriTahuPenerima(Collection $daftar, SuratMasuk $surat, User $dari): void
    {
        foreach ($daftar as $d) {
            $d->loadMissing('keJabatan', 'keUser');
            // WA khusus dikirim di bawah; notifikasi ini tidak dicerminkan agar tidak ganda
            Notifikasi::tanpaWa(fn () => Notifikasi::kirim($d->ke_user_id ? null : $d->keJabatan, $d->keUser, 'Disposisi surat masuk dari '.$dari->name,
                "{$surat->pengirim} ({$surat->sifatLabel()}) · ".str($surat->perihal)->limit(100).($d->catatan ? ' · Catatan: '.str($d->catatan)->limit(80) : ''),
                route('arsip.show', $surat), 'surat'));
            $this->wa->kirimKe($d->ke_user_id ? null : $d->keJabatan, $d->keUser, 'Disposisi surat masuk',
                "Dari {$dari->name}\nSurat: {$surat->pengirim} ({$surat->sifatLabel()})\nPerihal: ".str($surat->perihal)->limit(120).($d->catatan ? "\nCatatan: ".str($d->catatan)->limit(150) : ''),
                route('arsip.show', $surat), 'disposisi', $d);
        }
    }
}
