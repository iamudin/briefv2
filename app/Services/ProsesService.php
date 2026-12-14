<?php

namespace App\Services;

use App\Models\BebasTugas;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\Siap;
use App\Models\Tugas;
use App\Support\Jam;
use Illuminate\Support\Facades\Cache;

/** Proses otomatis terjadwal (Bagian 13.3 proposal). */
class ProsesService
{
    public function __construct(protected TugasService $tugas, protected EvaluasiService $eval) {}

    protected function catat(string $nama, string $hasil): string
    {
        Cache::forever('proses.'.$nama, ['waktu' => now()->toDateTimeString(), 'hasil' => $hasil]);

        return $hasil;
    }

    public function terbitRutin(): string
    {
        return $this->catat('terbit', $this->tugas->terbitkanRutin(now()).' tugas rutin diterbitkan');
    }

    /**
     * Pengingat sebelum batas bagi tugas (07.45 Eselon III / JF Madya, 08.15 Eselon IV / Ketua Tim) kepada atasan
     * yang masih punya bawahan bertugas yang belum menerima tugas darinya hari ini. Dikirim di aplikasi
     * dan WhatsApp. Pemegang yang bebas tugas (tanpa Plh) dilewati; tiap jabatan diingatkan sekali sehari.
     */
    public function pengingatArahan(string $tingkat): string
    {
        $kunci = 'pengingat_'.$tingkat;
        if (! Jam::hariKerja(now())) {
            return $this->catat($kunci, 'bukan hari kerja');
        }
        $hari = today()->toDateString();
        $jenjang = $tingkat === 'eselon3' ? ['eselon3', 'jf_madya'] : ['eselon4', 'jf_muda'];
        $batas = Jam::batasArahan($tingkat);
        $bebas = BebasTugas::userIdsPada($hari);
        $sudah = Notifikasi::where('jenis', 'pengingat_bagi')->where('created_at', '>=', today())->pluck('jabatan_id');
        $n = 0;
        foreach (Jabatan::whereIn('jenjang', $jenjang)->where('aktif', true)->whereNotIn('id', $sudah)->with('pegawai', 'plh')->get() as $j) {
            if (! $j->pelaksana() || $j->bebasTugasHariIni()) {
                continue;
            }
            // Bawahan bertugas: staf langsung + jabatan pejabat bawahan yang ada pelaksananya (tidak bebas tugas)
            $staf = $j->stafLangsung()->whereNotIn('id', $bebas)->pluck('id');
            $pejabat = $j->pejabatBawahan()->filter(fn ($b) => $b->pelaksana() && ! $b->bebasTugasHariIni())->pluck('id');
            $diberi = Tugas::where('tanggal', $hari)->where('pemberi_jabatan_id', $j->id)->pemicuSiap()->get(['pic_user_id', 'pic_jabatan_id']);
            $belum = $staf->diff($diberi->pluck('pic_user_id')->filter())->count()
                + $pejabat->diff($diberi->whereNull('pic_user_id')->pluck('pic_jabatan_id'))->count();
            if ($belum === 0) {
                continue;
            }
            Notifikasi::kirim($j, null, 'Segera bagikan tugas ke bawahan',
                "Batas bagi tugas pukul {$batas->format('H.i')}. {$belum} bawahan belum menerima tugas dari Anda hari ini; tombol SIAP mereka baru muncul setelah tugas pertama diterima.",
                route('tim.bagi'), 'pengingat_bagi');
            $n++;
        }

        return $this->catat($kunci, "$n atasan diingatkan");
    }

    /**
     * Pengingat SIAP (08.30) kepada pegawai yang tidak bebas tugas, sudah menerima tugas dari atasan,
     * tetapi belum menekan SIAP. Dikirim di aplikasi dan WhatsApp; tiap pegawai sekali sehari.
     */
    public function pengingatSiap(): string
    {
        if (! Jam::hariKerja(now())) {
            return $this->catat('pengingat_siap', 'bukan hari kerja');
        }
        $hari = today()->toDateString();
        $users = $this->eval->penerimaBertugas(null, today());
        $holder = $users->filter(fn ($u) => $u->jabatan->isPejabat())->mapWithKeys(fn ($u) => [$u->jabatan_id => $u->id]);
        $pemicu = $this->eval->pemicuSiap($hari, $holder);
        $sudahSiap = Siap::where('tanggal', $hari)->pluck('user_id');
        $sudahDiingat = Notifikasi::where('jenis', 'pengingat_siap')->where('created_at', '>=', today())->pluck('user_id');
        $n = 0;
        foreach ($users->whereIn('id', array_keys($pemicu))->whereNotIn('id', $sudahSiap)->whereNotIn('id', $sudahDiingat) as $u) {
            $batas = Siap::batasUntuk($pemicu[$u->id], today());
            Notifikasi::create(['user_id' => $u->id, 'jenis' => 'pengingat_siap', 'judul' => 'Segera tekan SIAP',
                'isi' => 'Tugas dari atasan sudah masuk. Tekan SIAP sebelum pukul '.$batas->format('H.i').'.', 'url' => route('hari-ini')]);
            $n++;
        }

        return $this->catat('pengingat_siap', "$n pegawai diingatkan");
    }

    public function pengingatLaporan(): string
    {
        $sudah = Laporan::where('tanggal', today()->toDateString())->distinct()->pluck('user_id');
        $n = 0;
        foreach ($this->eval->penerimaBertugas()->filter(fn ($u) => ! $u->jabatan->isPejabat())->whereNotIn('id', $sudah) as $u) {
            Notifikasi::create(['user_id' => $u->id, 'jenis' => 'pengingat', 'judul' => 'Pengingat laporan', 'isi' => 'Batas laporan pukul '.Jam::teks('batas_laporan').'.', 'url' => route('lapor')]);
            $n++;
        }

        return $this->catat('pengingat_laporan', "$n pegawai diingatkan");
    }

    /** Tandai instruksi prioritas yang belum ditanggapi melewati batas. */
    public function cekPrioritas(): string
    {
        $n = 0;
        foreach (InstruksiPrioritas::whereNull('ditanggapi_at')->where('batas_tanggap_at', '<', now())->whereHas('arahan', fn ($q) => $q->where('tanggal', today()->toDateString()))->get() as $i) {
            Notifikasi::kirim($i->arahan->pengirimJabatan, null, 'Instruksi prioritas belum ditanggapi', $i->tujuan->nama.': '.$i->isi, route('kepatuhan', ['tab' => 'pr']), 'prioritas');
            $n++;
        }

        return $this->catat('prioritas', "$n instruksi melewati batas tanggap");
    }

    public function evaluasiHarian(): string
    {
        $rows = $this->eval->hitungRekap(now());
        $tp = $rows->where('patuh', false)->count();
        foreach (Jabatan::where('jenjang', 'kadis')->get() as $k) {
            Notifikasi::kirim($k, null, 'Evaluasi harian '.Jam::teks('batas_verifikasi'), "$tp pegawai tidak patuh. Buka Kelompok Pembinaan untuk pengarahan.", route('pembinaan'), 'evaluasi');
        }

        return $this->catat('evaluasi', $rows->count()." pegawai dievaluasi, $tp tidak patuh");
    }

    public function tutupHari(): string
    {
        $inisiatif = $this->tugas->tutupInisiatif(now());
        $n = $this->tugas->bawaKeBesok(now());
        $this->eval->hitungRekap(now());

        return $this->catat('tutup', "$n tugas terbawa ke hari kerja berikutnya".($inisiatif ? ", $inisiatif inisiatif tidak dilaporkan ditutup" : ''));
    }

    /** Retensi data lokasi: koordinat mentah dihapus setelah N hari (status rekap tetap). */
    public function retensiLokasi(): string
    {
        $batas = now()->subDays(Pengaturan::int('aturan.retensi_koordinat_hari'))->toDateString();
        $a = Siap::where('tanggal', '<', $batas)->whereNotNull('lat')->update(['lat' => null, 'lng' => null, 'akurasi_m' => null]);
        $b = Laporan::where('tanggal', '<', $batas)->whereNotNull('lat')->update(['lat' => null, 'lng' => null, 'akurasi_m' => null]);

        return $this->catat('retensi', ($a + $b).' koordinat lama dihapus');
    }

    public static function daftar(): array
    {
        return [
            'terbit' => ['Terbitkan tugas rutin', 'jam.terbit_rutin', 'terbitRutin'],
            'pengingat_eselon3' => ['Pengingat bagi tugas Eselon III (aplikasi + WhatsApp)', '07.45', 'pengingatArahan:eselon3'],
            'pengingat_eselon4' => ['Pengingat bagi tugas Eselon IV / Ketua Tim (aplikasi + WhatsApp)', '08.15', 'pengingatArahan:eselon4'],
            'pengingat_siap' => ['Pengingat SIAP (aplikasi + WhatsApp)', '08.30', 'pengingatSiap'],
            'prioritas' => ['Cek instruksi prioritas lewat batas', 'tiap 10 menit', 'cekPrioritas'],
            'pengingat_laporan' => ['Pengingat laporan', '14.15', 'pengingatLaporan'],
            'evaluasi' => ['Evaluasi harian & kunci indikator', 'jam.batas_verifikasi', 'evaluasiHarian'],
            'tutup' => ['Tutup hari: bawa tugas tertunda', '23.00', 'tutupHari'],
            'retensi' => ['Retensi koordinat lokasi', '01.00', 'retensiLokasi'],
        ];
    }

    public function jalankan(string $kunci): string
    {
        [$label, $jam, $metode] = self::daftar()[$kunci];
        [$m, $arg] = array_pad(explode(':', $metode), 2, null);

        return $arg ? $this->{$m}($arg) : $this->{$m}();
    }
}
