<?php

namespace App\Services;

use App\Enums\Jenjang;
use App\Models\AuditLog;
use App\Models\BebasTugas;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\RekapHarian;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bebas Tugas: pegawai (semua bawahan Kepala Dinas) mengajukan cuti / izin / sakit
 * dengan keterangan dan bukti ke atasan langsung. Setelah disetujui, pegawai tidak muncul
 * sebagai penerima instruksi harian dan tidak dinilai pada rentang tanggal tersebut.
 */
class BebasTugasService
{
    public const DISK = 'local';

    /** Pegawai boleh mengajukan: punya jabatan definitif yang beratasan (bukan Kepala Dinas). */
    public static function bolehAjukan(User $user): bool
    {
        return (bool) $user->jabatan?->atasan_id && $user->aktif;
    }

    /** Jumlah pengajuan bawahan yang menunggu keputusan jabatan aktif. */
    public static function tertunda(?Jabatan $jabatan): int
    {
        return $jabatan ? BebasTugas::where('atasan_jabatan_id', $jabatan->id)->where('status', 'menunggu')->count() : 0;
    }

    public function ajukan(User $user, array $data, UploadedFile $bukti): BebasTugas
    {
        abort_unless(static::bolehAjukan($user), 403);
        $mulai = $data['mulai'];
        $sampai = $data['sampai'];
        if (BebasTugas::where('user_id', $user->id)->whereIn('status', ['menunggu', 'disetujui'])->beririsan($mulai, $sampai)->exists()) {
            throw ValidationException::withMessages(['mulai' => 'Rentang tanggal ini beririsan dengan pengajuan Anda yang masih menunggu atau sudah disetujui.']);
        }
        $jab = $user->jabatan;
        $nama = $bukti->getClientOriginalName();
        $path = $bukti->store('bebas-tugas/'.now()->format('Y/m'), static::DISK);

        $bt = BebasTugas::create([
            'user_id' => $user->id,
            'jabatan_id' => $jab->id,
            'atasan_jabatan_id' => $jab->atasan_id,
            'jenis' => $data['jenis'],
            'mulai' => $mulai,
            'sampai' => $sampai,
            'keterangan' => $data['keterangan'],
            'bukti_path' => $path,
            'bukti_nama' => mb_substr($nama, 0, 250),
            'bukti_mime' => $bukti->getMimeType(),
            'status' => 'menunggu',
        ]);
        Notifikasi::kirim($jab->atasan, $jab->atasan?->isPejabat() ? null : $jab->atasan?->pemegang(),
            'Pengajuan '.mb_strtolower($bt->jenisLabel()).' dari '.$user->name, $bt->rentangTeks().' · '.str($bt->keterangan)->limit(100)->toString(), route('bebas-tugas'), 'bebas_tugas');
        AuditLog::catat('ajukan_bebas_tugas', $bt, ['jenis' => $bt->jenis, 'mulai' => $mulai, 'sampai' => $sampai]);

        return $bt;
    }

    /** Keputusan atasan langsung (jabatan penyetuju = jabatan aktif). */
    public function putuskan(BebasTugas $bt, bool $setuju, Jabatan $oleh, User $olehUser, ?string $catatan = null): void
    {
        abort_unless((int) $bt->atasan_jabatan_id === $oleh->id && $bt->status === 'menunggu', 403);
        DB::transaction(function () use ($bt, $setuju, $olehUser, $catatan) {
            $bt->update([
                'status' => $setuju ? 'disetujui' : 'ditolak',
                'diputus_at' => now(),
                'diputus_user_id' => $olehUser->id,
                'catatan_putusan' => $catatan ?: null,
            ]);
            if ($setuju) {
                // Dikecualikan dari penilaian: hapus rekap yang mungkin sudah terhitung pada rentang ini
                RekapHarian::where('user_id', $bt->user_id)
                    ->whereBetween('tanggal', [$bt->mulai->toDateString(), $bt->sampai->toDateString()])->delete();
            }
        });
        Notifikasi::kirim(null, $bt->user, ucfirst($bt->jenisLabel()).' '.($setuju ? 'disetujui' : 'ditolak').' oleh '.$oleh->nama,
            $bt->rentangTeks().($catatan ? ' · Catatan: '.$catatan : ''), route('bebas-tugas'), 'bebas_tugas');
        AuditLog::catat($setuju ? 'setujui_bebas_tugas' : 'tolak_bebas_tugas', $bt, ['catatan' => $catatan]);
    }

    /** Pengaju membatalkan pengajuan yang belum diputus. */
    public function batalkan(BebasTugas $bt, User $user): void
    {
        abort_unless((int) $bt->user_id === $user->id && $bt->status === 'menunggu', 403);
        $bt->update(['status' => 'dibatalkan']);
        AuditLog::catat('batal_bebas_tugas', $bt);
    }

    /** Boleh melihat bukti: pengaju, jabatan penyetuju (termasuk Plh/pengganti), Kepala Dinas, Super Admin. */
    public static function bolehLihat(BebasTugas $bt, User $user, ?Jabatan $jabatan): bool
    {
        return (int) $bt->user_id === $user->id
            || ($jabatan && (int) $bt->atasan_jabatan_id === $jabatan->id)
            || $jabatan?->jenjang === Jenjang::Kadis
            || $user->isSuperAdmin();
    }
}
