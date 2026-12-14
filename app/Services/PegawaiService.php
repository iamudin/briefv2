<?php

namespace App\Services;

use App\Models\Jabatan;
use App\Models\RiwayatJabatan;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;

class PegawaiService
{
    /**
     * Tetapkan jabatan pegawai (mutasi). Riwayat lama ditutup, riwayat baru dibuka.
     * Jabatan pejabat hanya satu pemegang — pemegang lama dilepas. Data jabatan
     * (tupoksi, arahan, verifikasi, teguran) tetap pada jabatan sehingga dilihat pejabat baru.
     */
    public function tetapkanJabatan(User $u, ?int $jabatanBaru, CarbonInterface|string|null $mulai = null, ?string $dasar = null, ?int $olehUserId = null): void
    {
        if ((int) $u->jabatan_id === (int) $jabatanBaru) {
            return;
        }
        $tgl = Date::parse($mulai ?? today())->startOfDay();
        $kemarin = $tgl->subDay()->toDateString();

        RiwayatJabatan::where('user_id', $u->id)->whereNull('selesai')
            ->when($jabatanBaru, fn ($q) => $q->where('jabatan_id', '!=', $jabatanBaru))
            ->update(['selesai' => $kemarin]);

        if ($jabatanBaru) {
            $j = Jabatan::findOrFail($jabatanBaru);
            if ($j->isPejabat()) {
                foreach (User::where('jabatan_id', $jabatanBaru)->where('id', '!=', $u->id)->get() as $holder) {
                    $holder->update(['jabatan_id' => null]);
                    RiwayatJabatan::where('user_id', $holder->id)->where('jabatan_id', $jabatanBaru)->whereNull('selesai')->update(['selesai' => $kemarin]);
                }
            }
            if (! RiwayatJabatan::where('user_id', $u->id)->where('jabatan_id', $jabatanBaru)->whereNull('selesai')->exists()) {
                RiwayatJabatan::create(['user_id' => $u->id, 'jabatan_id' => $jabatanBaru, 'mulai' => $tgl->toDateString(), 'dasar' => $dasar, 'dicatat_oleh' => $olehUserId]);
            }
        }
        $u->forceFill(['jabatan_id' => $jabatanBaru])->save();
    }
}
