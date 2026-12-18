<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BebasTugas;
use App\Models\ButirTugasRutin;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\LaporanBukti;
use App\Models\Notifikasi;
use App\Models\Tugas;
use App\Models\User;
use App\Support\Jam;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class TugasService
{
    /**
     * 06.30 — terbitkan tugas rutin dari tupoksi aktif (dikelola admin di Master Data → Tupoksi).
     * Butir dengan PIC jabatan staf -> tugas ke setiap pemegang (user);
     * PIC jabatan pejabat -> tugas ke jabatan (dilihat pejabat yang menjabat).
     */
    public function terbitkanRutin(?CarbonInterface $tanggal = null): int
    {
        $tgl = Carbon::parse(($tanggal ?? now())->toDateString());
        if (! Jam::hariKerja($tgl)) {
            return 0;
        }
        $jumlah = 0;
        $butirs = ButirTugasRutin::aktif()->whereHas('pic', fn ($q) => $q->where('aktif', true))
            ->with(['pic.pegawai', 'pic.atasan'])->orderBy('urutan')->orderBy('id')->get();

        DB::transaction(function () use ($butirs, $tgl, &$jumlah) {
            foreach ($butirs as $butir) {
                if ($butir->terbitPada($tgl)) {
                    $jumlah += $this->terbitkanButir($butir, $butir->pic->atasan, $tgl);
                }
            }
        });

        return $jumlah;
    }

    public function terbitkanButir(ButirTugasRutin $butir, ?Jabatan $pemberi, CarbonInterface $tgl, ?User $hanyaUntuk = null): int
    {
        $pic = $butir->pic;
        $n = 0;
        $base = [
            'tanggal' => $tgl->toDateString(),
            'judul' => $butir->uraian,
            'sumber' => 'rutin',
            'output' => $butir->output,
            'tenggat' => $butir->tenggat ?: Jam::teks(Jam::kunciLaporan($pic)),
            'pemberi_jabatan_id' => $pemberi?->id,
            'butir_rutin_id' => $butir->id,
            'pic_jabatan_id' => $pic->id,
        ];
        if ($pic->isPejabat()) {
            $exists = Tugas::where('tanggal', $base['tanggal'])->where('butir_rutin_id', $butir->id)->whereNull('pic_user_id')->exists();
            if (! $exists) {
                Tugas::create($base);
                $n++;
            }

            return $n;
        }
        // Pegawai yang bebas tugas (cuti/izin/sakit disetujui) tidak menerima tugas rutin hari itu
        $bebas = BebasTugas::userIdsPada($tgl);
        $users = $hanyaUntuk ? collect([$hanyaUntuk]) : $pic->pegawai->where('aktif', true)->whereNotIn('id', $bebas);
        foreach ($users as $u) {
            $exists = Tugas::where('tanggal', $base['tanggal'])->where('butir_rutin_id', $butir->id)->where('pic_user_id', $u->id)->exists();
            if (! $exists) {
                Tugas::create($base + ['pic_user_id' => $u->id]);
                $n++;
            }
        }

        return $n;
    }

    /** Pegawai bebas tugas (cuti / izin / sakit) dan jabatan yang pemegangnya bebas tugas tanpa Plh tidak menerima tugas. */
    protected function pastikanBertugas(User|Jabatan|null $ke): void
    {
        $bebas = $ke instanceof User ? BebasTugas::untuk($ke) : $ke?->bebasTugasHariIni();
        abort_if($bebas !== null, 422, 'Penerima sedang bebas tugas hari ini.');
    }

    /** Buat tugas khusus dari atasan (ke staf atau ke jabatan pejabat). */
    public function beriTugas(array $data, Jabatan $pemberi, User $olehUser, ?User $staf = null, ?Jabatan $kePejabat = null): Tugas
    {
        $this->pastikanBertugas($staf ?? $kePejabat);
        $tugas = Tugas::create([
            'tanggal' => $data['tanggal'] ?? now()->toDateString(),
            'judul' => $data['judul'],
            'keterangan' => $data['keterangan'] ?? null,
            'sumber' => $data['sumber'] ?? 'atasan',
            'output' => $data['output'] ?? null,
            'lampiran_path' => $data['lampiran_path'] ?? null,
            'lampiran_nama' => $data['lampiran_nama'] ?? null,
            'tenggat' => $data['tenggat'] ?? Jam::teks(Jam::kunciLaporan($staf?->jabatan ?? $kePejabat)),
            'pic_user_id' => $staf?->id,
            'pic_jabatan_id' => $staf ? $staf->jabatan_id : $kePejabat?->id,
            'pemberi_jabatan_id' => $pemberi->id,
            'pemberi_user_id' => $olehUser->id,
            'arahan_id' => $data['arahan_id'] ?? null,
            'instruksi_id' => $data['instruksi_id'] ?? null,
        ]);
        Notifikasi::kirim($kePejabat, $staf, 'Tugas baru dari '.$pemberi->nama, $tugas->judul.' · tenggat '.$tugas->tenggat, route('hari-ini'), 'tugas');

        return $tugas;
    }

    /**
     * Turunkan / alihkan tugas ke anggota: staf (melekat pada user) atau jabatan pejabat
     * bawahan (melekat pada jabatan). Tugas milik jabatan diturunkan sebagai tugas anak.
     */
    public function alihkan(Tugas $tugas, User|Jabatan $ke, Jabatan $oleh, User $olehUser): Tugas
    {
        $this->pastikanBertugas($ke);
        $tujuan = $ke instanceof User
            ? ['pic_user_id' => $ke->id, 'pic_jabatan_id' => $ke->jabatan_id]
            : ['pic_user_id' => null, 'pic_jabatan_id' => $ke->id];
        if ($tugas->pic_user_id === null) {
            // tugas milik jabatan pejabat -> turunkan sebagai tugas anak; meneruskan terhitung mengerjakan (ikut tenggat)
            $tugas->update(['status' => 'dialihkan', 'selesai_at' => now(), 'tepat_waktu' => now()->lte(Jam::pada($tugas->tenggat, $tugas->tanggal))]);
            $this->tanggapiInstruksi($tugas, $olehUser);
            $baru = $tugas->replicate(['status', 'selesai_at', 'tepat_waktu']);
            $baru->fill($tujuan + [
                'induk_id' => $tugas->id, 'pemberi_jabatan_id' => $oleh->id, 'pemberi_user_id' => $olehUser->id, 'status' => 'baru',
                'sumber' => $tugas->sumber === 'rutin' ? 'rutin' : ($tugas->sumber === 'prioritas' ? 'prioritas' : 'atasan'),
            ])->save();
        } else {
            $tugas->update($tujuan + ['pemberi_jabatan_id' => $oleh->id, 'pemberi_user_id' => $olehUser->id]);
            $baru = $tugas;
        }
        Notifikasi::kirim($ke instanceof Jabatan ? $ke : null, $ke instanceof User ? $ke : null,
            'Tugas diteruskan kepada Anda', $baru->judul.' · tenggat '.$baru->tenggat, route('hari-ini'), 'tugas');

        return $baru;
    }

    /**
     * Jabatan yang memverifikasi laporan atas tugas ini: pemberi tugas bila tugas diinstruksikan /
     * diteruskan seseorang (mis. instruksi prioritas -> Kepala Dinas), selain itu atasan langsung pelapor.
     * Null = tidak ada verifikator (langsung diterima).
     */
    public function tujuanVerifikasi(Tugas $tugas, ?Jabatan $pelapor): ?int
    {
        if ($tugas->pemberi_user_id && $tugas->pemberi_jabatan_id && (int) $tugas->pemberi_jabatan_id !== $pelapor?->id) {
            return (int) $tugas->pemberi_jabatan_id;
        }

        return $pelapor?->atasan_id;
    }

    /** Catat laporan tugas oleh pemiliknya. */
    public function lapor(Tugas $tugas, User $user, ?Jabatan $jabatan, array $data): Laporan
    {
        abort_if($tugas->inisiatifLewat(), 422, 'Tugas inisiatif hanya dapat dilaporkan pada hari dibuat.');
        $laporan = $this->catat($tugas, $user, $jabatan, $data, $this->tujuanVerifikasi($tugas, $jabatan), true);
        $this->tanggapiInstruksi($tugas, $user);

        return $laporan;
    }

    protected function catat(Tugas $tugas, User $user, ?Jabatan $jabatan, array $data, ?int $tujuan, bool $milik): Laporan
    {
        $now = now();
        $langsung = $tujuan === null;
        $laporan = Laporan::create([
            'tugas_id' => $tugas->id,
            'user_id' => $user->id,
            'jabatan_id' => $jabatan?->id,
            'tanggal' => $tugas->tanggal->toDateString(),
            'status_hasil' => $data['status_hasil'],
            'hasil' => $data['hasil'],
            'dilaporkan_at' => $now,
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
            'akurasi_m' => $data['akurasi_m'] ?? null,
            'lokasi_kerja_id' => $data['lokasi_kerja_id'] ?? null,
            'jarak_m' => $data['jarak_m'] ?? null,
            'dalam_radius' => $data['dalam_radius'] ?? false,
            'dinas_luar' => $data['dinas_luar'] ?? false,
            'tujuan_dinas_luar' => $data['tujuan_dinas_luar'] ?? null,
            'jumlah_bukti' => $data['jumlah_bukti'] ?? 0,
            'verifikasi' => $langsung ? 'diterima' : 'menunggu',
            'tujuan_jabatan_id' => $tujuan,
            'asal_laporan_id' => $data['asal_laporan_id'] ?? null,
            'pengantar' => $data['pengantar'] ?? null,
        ]);
        if ($milik) {
            $tenggat = Jam::pada($tugas->tenggat, $tugas->tanggal);
            $tugas->update([
                'status' => $langsung && $data['status_hasil'] === 'tuntas' ? 'tuntas' : 'dilaporkan',
                'selesai_at' => $data['status_hasil'] === 'tuntas' ? $now : null,
                'tepat_waktu' => $data['status_hasil'] === 'tuntas' ? $now->lte($tenggat) : null,
            ]);
        }
        if ($tujuan && ($data['asal_laporan_id'] ?? null)) {
            Notifikasi::kirim(Jabatan::find($tujuan), null, 'Laporan diteruskan dari '.($jabatan?->nama ?? $user->name), $tugas->judul, route('tim.verifikasi'), 'verifikasi');
        }

        return $laporan;
    }

    public const MAKS_BUKTI = 5;

    /** Simpan berkas bukti laporan (disk privat, dibuka lewat rute berhak akses) dan perbarui jumlahnya. */
    public function simpanBukti(Laporan $laporan, array $files): void
    {
        foreach ($files as $file) {
            $path = $file->store('bukti/'.now()->format('Y/m'), LaporanBukti::DISK);
            $laporan->buktis()->create(['path' => $path, 'nama' => mb_substr($file->getClientOriginalName(), 0, 250), 'mime' => $file->getMimeType(), 'ukuran' => $file->getSize()]);
        }
        $laporan->update(['jumlah_bukti' => $laporan->buktis()->count()]);
    }

    /**
     * Revisi laporan oleh pelapor sebelum diverifikasi: hasil, status hasil, dan bukti (hapus / tambah).
     * Laporan yang sama diperbarui (bukan laporan baru); lokasi & jam lapor awal tetap. Bila status
     * berubah menjadi tuntas, ketepatan waktu dinilai dari jam revisi terhadap tenggat.
     */
    public function revisiLaporan(Laporan $laporan, User $user, ?Jabatan $jabatan, array $data, array $hapusBuktiIds = [], array $fileBaru = []): Laporan
    {
        $hapusPath = [];
        $hasil = DB::transaction(function () use ($laporan, $user, $jabatan, $data, $hapusBuktiIds, $fileBaru, &$hapusPath) {
            $l = Laporan::whereKey($laporan->id)->lockForUpdate()->firstOrFail();
            abort_unless($l->bolehDirevisi($user, $jabatan), 422, 'Laporan sudah diverifikasi sehingga tidak dapat direvisi.');
            $hapus = $l->buktis()->whereIn('id', $hapusBuktiIds)->get();
            abort_if($l->buktis()->count() - $hapus->count() + count($fileBaru) > self::MAKS_BUKTI, 422, 'Maksimal '.self::MAKS_BUKTI.' berkas bukti.');

            $lamaTuntas = $l->status_hasil === 'tuntas';
            $l->update([
                'hasil' => $data['hasil'],
                'status_hasil' => $data['status_hasil'],
                'direvisi_at' => now(),
                'jumlah_revisi' => min(255, $l->jumlah_revisi + 1),
            ]);
            foreach ($hapus as $b) {
                $hapusPath[] = $b->path;
                $b->delete();
            }
            $this->simpanBukti($l, $fileBaru);

            $tugas = $l->tugas;
            if ($data['status_hasil'] === 'tuntas' && ! $lamaTuntas) {
                $tugas->update(['selesai_at' => now(), 'tepat_waktu' => now()->lte(Jam::pada($tugas->tenggat, $tugas->tanggal))]);
            } elseif ($data['status_hasil'] !== 'tuntas') {
                $tugas->update(['selesai_at' => null, 'tepat_waktu' => null]);
            }
            AuditLog::catat('revisi_laporan', $l, ['hapus_bukti' => $hapus->count(), 'bukti_baru' => count($fileBaru)]);

            return $l->fresh(['buktis']);
        });
        // Berkas lama dihapus setelah transaksi berhasil
        LaporanBukti::hapusBerkas($hapusPath);

        return $hasil;
    }

    /**
     * Teruskan laporan bawahan yang sudah DITERIMA ke atasan (berjenjang s.d. Kepala Dinas).
     * Bila tugas bawahan adalah turunan tugas jabatan penerus, laporan menjadi laporan penerus atas
     * tugasnya sendiri (terhitung mengerjakan, tetap mengikuti tenggat); selain itu diteruskan sebagai
     * laporan atas tugas yang sama untuk diverifikasi atasan penerus.
     */
    public function teruskanLaporan(Laporan $asal, Jabatan $oleh, User $olehUser, ?string $pengantar = null): Laporan
    {
        abort_unless($asal->verifikasi === 'diterima' && (int) $asal->tujuan_jabatan_id === $oleh->id, 403, 'Hanya laporan yang Anda terima yang dapat diteruskan.');
        abort_unless($oleh->atasan_id !== null, 403, 'Jabatan ini tidak memiliki atasan.');
        abort_if($asal->sudahDiteruskan() !== null, 422, 'Laporan ini sudah diteruskan.');

        $tugas = $asal->tugas;
        $induk = $tugas->induk;
        $milik = $induk && $induk->pic_user_id === null && (int) $induk->pic_jabatan_id === $oleh->id
            && in_array($induk->status, ['dialihkan', 'dikembalikan', 'baru'], true);
        $target = $milik ? $induk : $tugas;
        $tujuan = $milik ? $this->tujuanVerifikasi($target, $oleh) : $oleh->atasan_id;
        $akar = $asal->akar();

        $laporan = $this->catat($target, $olehUser, $oleh, [
            'status_hasil' => $asal->status_hasil,
            'hasil' => $asal->hasil,
            'jumlah_bukti' => (int) $akar->jumlah_bukti,
            'asal_laporan_id' => $asal->id,
            'pengantar' => $pengantar ?: null,
        ], $tujuan, $milik);
        if ($milik) {
            $this->tanggapiInstruksi($target, $olehUser);
        }
        if ($laporan->verifikasi === 'diterima') {
            $this->sinkronInstruksi($laporan, 'diterima');
        }
        AuditLog::catat('teruskan_laporan', $laporan, ['asal' => $asal->id, 'tujuan' => $tujuan]);

        return $laporan;
    }

    /** Verifikasi laporan oleh jabatan tujuan (pemberi tugas / atasan, termasuk Kepala Dinas). */
    public function verifikasi(Laporan $laporan, string $putusan, Jabatan $oleh, User $olehUser, ?string $catatan = null): void
    {
        $laporan->update([
            'verifikasi' => $putusan,
            'verifikator_jabatan_id' => $oleh->id,
            'verifikator_user_id' => $olehUser->id,
            'diverifikasi_at' => now(),
            'catatan_verifikasi' => $catatan,
        ]);
        $tugas = $laporan->tugas;
        // Penerusan informatif atas tugas orang lain tidak mengubah status tugas itu
        if ($laporan->milikTugas()) {
            if ($putusan === 'diterima') {
                $tugas->update(['status' => $laporan->status_hasil === 'tuntas' ? 'tuntas' : 'baru']);
            } else {
                $tugas->update(['status' => 'dikembalikan', 'selesai_at' => null, 'tepat_waktu' => null]);
            }
            $this->sinkronInstruksi($laporan, $putusan);
        }
        // Laporan pejabat -> notifikasi ke jabatan; staf -> ke user
        $keJabatan = $laporan->jabatan?->isPejabat() ? $laporan->jabatan : null;
        Notifikasi::kirim($keJabatan, $keJabatan ? null : $laporan->user, 'Laporan '.($putusan === 'diterima' ? 'diterima' : 'dikembalikan').' oleh '.$oleh->nama,
            $tugas->judul.($catatan ? ' · Catatan: '.$catatan : ''), route('hari-ini'), 'verifikasi');
    }

    /** Instruksi prioritas: tugas akarnya (milik jabatan tujuan) menentukan status tuntas. */
    protected function instruksiAkar(Tugas $tugas): ?InstruksiPrioritas
    {
        $ins = $tugas->instruksi_id ? $tugas->instruksi : null;

        return $ins && $tugas->pic_user_id === null && (int) $tugas->pic_jabatan_id === (int) $ins->tujuan_jabatan_id ? $ins : null;
    }

    protected function sinkronInstruksi(Laporan $laporan, string $putusan): void
    {
        $ins = $this->instruksiAkar($laporan->tugas);
        if (! $ins) {
            return;
        }
        if ($putusan === 'diterima' && $laporan->status_hasil === 'tuntas') {
            $ins->update(['status' => 'tuntas', 'tuntas_at' => now(), 'tindak_lanjut' => str($laporan->akar()->hasil)->limit(500)->toString()]);
        } elseif ($ins->status === 'tuntas' || $putusan === 'dikembalikan') {
            $ins->update(['status' => $ins->ditanggapi_at ? 'ditanggapi' : 'baru', 'tuntas_at' => null]);
        }
    }

    /** Meneruskan atau melaporkan instruksi prioritas sekaligus dianggap menanggapinya. */
    protected function tanggapiInstruksi(Tugas $tugas, User $user): void
    {
        if (($ins = $this->instruksiAkar($tugas)) && ! $ins->ditanggapi_at) {
            app(ArahanService::class)->tanggapi($ins, $user);
        }
    }

    /**
     * Tugas inisiatif atas prakarsa sendiri: langsung aktif tanpa persetujuan atasan dan hanya berlaku hari ini.
     * Laporannya tetap diverifikasi atasan langsung.
     */
    public function tambahInisiatif(Jabatan $jabatan, User $user, array $data): Tugas
    {
        return Tugas::create([
            'tanggal' => today()->toDateString(),
            'judul' => $data['judul'],
            'sumber' => 'inisiatif',
            'output' => $data['output'] ?? null,
            'tenggat' => $data['tenggat'],
            'pic_user_id' => $jabatan->isPejabat() ? null : $user->id,
            'pic_jabatan_id' => $jabatan->id,
            'pemberi_jabatan_id' => $jabatan->atasan_id,
            'pemberi_user_id' => $user->id,
            'status' => 'baru',
        ]);
    }

    /** 23.00 — inisiatif yang tidak dilaporkan sampai hari berakhir ditutup: tidak terbawa dan tidak dinilai. */
    public function tutupInisiatif(?CarbonInterface $tanggal = null): int
    {
        return Tugas::where('sumber', 'inisiatif')->where('tanggal', '<=', ($tanggal ?? now())->toDateString())
            ->where('status', 'baru')->whereDoesntHave('laporans')->update(['status' => 'batal']);
    }

    /** 23.00 — tugas belum tuntas terbawa ke hari kerja berikutnya (kecuali rutin & inisiatif). */
    public function bawaKeBesok(?CarbonInterface $tanggal = null): int
    {
        $tgl = Carbon::parse(($tanggal ?? now())->toDateString());
        $besok = $tgl->copy()->addDay();
        while ($besok->isWeekend()) {
            $besok->addDay();
        }
        $n = 0;
        $sisa = Tugas::where('tanggal', $tgl->toDateString())->aktif()
            ->whereIn('status', ['baru', 'dikembalikan'])->whereNotIn('sumber', ['rutin', 'inisiatif'])->get();
        foreach ($sisa as $t) {
            $baru = $t->replicate(['selesai_at', 'tepat_waktu']);
            $baru->fill(['tanggal' => $besok->toDateString(), 'dibawa_dari' => $t->dibawa_dari ?? $t->tanggal, 'status' => 'baru'])->save();
            $n++;
        }

        return $n;
    }
}
