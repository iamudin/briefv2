<?php

namespace App\Services;

use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\Tugas;
use App\Models\User;
use App\Support\Jam;
use Illuminate\Support\Facades\DB;

class ArahanService
{
    /**
     * Kirim atau perbarui arahan hari ini untuk jabatan pengirim.
     * Ketepatan waktu dinilai dari kiriman PERTAMA; pembaruan tidak mengubahnya.
     */
    public function kirim(Jabatan $jabatan, User $user, string $isi, ?Arahan $induk = null): Arahan
    {
        $tingkat = $jabatan->jenjang->tingkatArahan();
        $batas = Jam::batasArahan($tingkat);
        $now = now();

        $arahan = Arahan::firstOrNew(['tanggal' => $now->toDateString(), 'pengirim_jabatan_id' => $jabatan->id]);
        $baru = ! $arahan->exists;
        $arahan->fill([
            'tingkat' => $tingkat,
            'pengirim_user_id' => $user->id,
            'induk_id' => $induk?->id,
            'isi' => $isi,
            'batas_at' => $batas,
        ]);
        if ($baru) {
            $arahan->dikirim_at = $now;
            $arahan->terlambat = $now->gt($batas);
        } else {
            $arahan->diperbarui_at = $now;
        }
        $arahan->save();

        foreach ($jabatan->pejabatBawahan() as $b) {
            Notifikasi::kirim($b, null, ($baru ? 'Arahan baru' : 'Arahan diperbarui').' dari '.$jabatan->nama, str($isi)->limit(140), route('beranda'), 'arahan');
        }
        if ($baru) {
            $this->teruskanBebasTugas($jabatan, $arahan);
        }

        return $arahan;
    }

    /**
     * Arahan otomatis pada jam batas tingkatnya bagi jabatan yang belum mengirim arahan hari ini:
     * - Kepala Dinas (jam arahan Kadis): arahan umum otomatis dari Jam & Target; sah, tidak terlambat.
     * - Eselon III / JF Madya dan Eselon IV / Ketua Tim (jam batasnya): arahan atasan diteruskan ke bawahan
     *   dan tercatat TIDAK tepat waktu, kecuali pemegangnya bebas tugas (hari itu tidak dinilai).
     *
     * @return int jumlah arahan otomatis yang dibuat
     */
    public function otomatis(string $tingkat): int
    {
        $jenjang = match ($tingkat) {
            'kadis' => ['kadis'],
            'eselon3' => ['eselon3', 'jf_madya'],
            'eselon4' => ['eselon4', 'jf_muda'],
        };
        $sudah = Arahan::where('tanggal', today()->toDateString())->pluck('pengirim_jabatan_id');
        $n = 0;
        foreach (Jabatan::whereIn('jenjang', $jenjang)->where('aktif', true)->whereNotIn('id', $sudah)->with('pegawai', 'plh')->get() as $j) {
            if (Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $j->id)->exists()) {
                continue; // sudah diteruskan otomatis karena pemegangnya bebas tugas
            }
            $induk = $j->atasan_id ? Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $j->atasan_id)->first() : null;
            $dinilai = $tingkat !== 'kadis' && $j->pelaksana() && ! $j->bebasTugasHariIni();
            $this->teruskanOtomatis($j, $induk, terlambat: (bool) $dinilai);
            $n++;
        }

        return $n;
    }

    /**
     * Buat arahan otomatis atas nama jabatan: isi = arahan atasan (diteruskan) atau arahan umum otomatis.
     * Bawahan (pejabat & staf yang bertugas) diberi tahu; bawahan pejabat yang bebas tugas ikut diteruskan.
     */
    public function teruskanOtomatis(Jabatan $jabatan, ?Arahan $induk, bool $terlambat): Arahan
    {
        $tingkat = $jabatan->jenjang->tingkatArahan();
        $isi = $induk?->isi ?: (string) Pengaturan::get('teks.arahan_otomatis');
        $arahan = Arahan::create([
            'tanggal' => today()->toDateString(), 'tingkat' => $tingkat, 'pengirim_jabatan_id' => $jabatan->id, 'pengirim_user_id' => null,
            'induk_id' => $induk?->id, 'isi' => $isi, 'dikirim_at' => now(), 'batas_at' => Jam::batasArahan($tingkat),
            'terlambat' => $terlambat, 'otomatis' => true,
        ]);

        $judul = $induk ? 'Arahan diteruskan otomatis dari '.$jabatan->nama : 'Arahan umum hari ini';
        foreach ($jabatan->pejabatBawahan() as $b) {
            Notifikasi::kirim($b, null, $judul, str($isi)->limit(140), route('beranda'), 'arahan');
        }
        $bebas = BebasTugas::userIdsPada(today()->toDateString());
        foreach ($jabatan->stafLangsung()->whereNotIn('id', $bebas) as $u) {
            Notifikasi::kirim(null, $u, $judul, str($isi)->limit(140), route('hari-ini'), 'arahan');
        }
        $this->teruskanBebasTugas($jabatan, $arahan);

        return $arahan;
    }

    /** Pejabat bawahan yang bebas tugas (tanpa Plh) tidak dapat memberi tugas: arahan langsung diteruskan ke bawahannya. */
    protected function teruskanBebasTugas(Jabatan $jabatan, Arahan $arahan): void
    {
        foreach ($jabatan->pejabatBawahan()->load('pegawai', 'plh') as $b) {
            if ($b->bebasTugasHariIni() && Arahan::where('tanggal', $arahan->tanggal->toDateString())->where('pengirim_jabatan_id', $b->id)->doesntExist()) {
                $this->teruskanOtomatis($b, $arahan, terlambat: false);
            }
        }
    }

    /**
     * Simpan instruksi prioritas Kadis (maks. 3/hari). Setiap instruksi menjadi tugas dari atasan
     * (sumber "prioritas") milik jabatan tujuan: dapat dilaporkan lewat Lapor Tugas atau diteruskan ke
     * bawahan, lalu diverifikasi Kepala Dinas.
     */
    public function instruksi(Arahan $arahan, array $items): void
    {
        $maks = Pengaturan::int('aturan.maks_prioritas');
        $menit = Pengaturan::int('menit.tanggap_prioritas');
        DB::transaction(function () use ($arahan, $items, $maks, $menit) {
            $simpanIds = [];
            foreach (array_slice($items, 0, $maks) as $it) {
                if (blank($it['isi'] ?? null) || blank($it['tujuan_jabatan_id'] ?? null)) {
                    continue;
                }
                $ins = ! empty($it['id']) ? InstruksiPrioritas::find($it['id']) : null;
                if ($ins) {
                    $ins->update(['isi' => $it['isi'], 'tujuan_jabatan_id' => $it['tujuan_jabatan_id'], 'tenggat' => $it['tenggat']]);
                } else {
                    $ins = $arahan->instruksi()->create([
                        'isi' => $it['isi'],
                        'tujuan_jabatan_id' => $it['tujuan_jabatan_id'],
                        'tenggat' => $it['tenggat'] ?: '12.00',
                        'batas_tanggap_at' => now()->addMinutes($menit),
                    ]);
                    Notifikasi::kirim($ins->tujuan, null, 'Instruksi prioritas Kepala Dinas', $ins->isi.' · tindak lanjuti (laporkan atau teruskan ke bawahan) ≤ '.$ins->batas_tanggap_at->format('H.i'), route('hari-ini'), 'prioritas');
                }
                $this->sinkronTugas($arahan, $ins);
                $simpanIds[] = $ins->id;
            }
            $hapus = $arahan->instruksi()->whereNotIn('id', $simpanIds)->whereNull('ditanggapi_at')->pluck('id');
            if ($hapus->isNotEmpty()) {
                // Tugasnya ikut dihapus selama belum ditindaklanjuti. Id dipilih dulu: MySQL menolak DELETE
                // pada tabel tugas dengan subquery ke tabel yang sama (cek tugas turunan) — error 1093.
                $tugasIds = Tugas::whereIn('instruksi_id', $hapus)->where('status', 'baru')
                    ->whereDoesntHave('laporans')->whereDoesntHave('anak')->pluck('id');
                Tugas::whereKey($tugasIds)->delete();
                InstruksiPrioritas::whereIn('id', $hapus)->delete();
            }
        });
    }

    /** Tugas akar instruksi untuk jabatan tujuan; diperbarui selama belum ditindaklanjuti. */
    protected function sinkronTugas(Arahan $arahan, InstruksiPrioritas $ins): Tugas
    {
        $data = [
            'judul' => str($ins->isi)->limit(250)->toString(),
            'keterangan' => $ins->isi,
            'tenggat' => $ins->tenggat,
            'pic_jabatan_id' => $ins->tujuan_jabatan_id,
        ];
        $t = Tugas::where('instruksi_id', $ins->id)->whereNull('induk_id')->first();
        if ($t) {
            if ($t->status === 'baru' && $t->laporans()->doesntExist()) {
                $t->update($data);
            }

            return $t;
        }

        return Tugas::create($data + [
            'tanggal' => $arahan->tanggal->toDateString(),
            'sumber' => 'prioritas',
            'pic_user_id' => null,
            'pemberi_jabatan_id' => $arahan->pengirim_jabatan_id,
            'pemberi_user_id' => $arahan->pengirim_user_id,
            'arahan_id' => $arahan->id,
            'instruksi_id' => $ins->id,
        ]);
    }

    public function tanggapi(InstruksiPrioritas $ins, User $user): void
    {
        if (! $ins->ditanggapi_at) {
            $ins->update(['ditanggapi_at' => now(), 'ditanggapi_user_id' => $user->id, 'status' => 'ditanggapi']);
        }
    }
}
