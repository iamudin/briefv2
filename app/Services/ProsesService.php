<?php

namespace App\Services;

use App\Models\Arahan;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\Siap;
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

    /** Pengingat sebelum batas arahan untuk tingkat eselon3 / eselon4. */
    public function pengingatArahan(string $tingkat): string
    {
        $jenjang = $tingkat === 'eselon3' ? ['eselon3', 'jf_madya'] : ['eselon4', 'jf_muda'];
        $sudah = Arahan::where('tanggal', today()->toDateString())->pluck('pengirim_jabatan_id');
        $n = 0;
        foreach (Jabatan::whereIn('jenjang', $jenjang)->whereNotIn('id', $sudah)->get() as $j) {
            Notifikasi::kirim($j, null, 'Pengingat arahan', 'Batas kirim arahan pukul '.Jam::teks('batas_'.$tingkat).'. Tim Anda menunggu.', route($tingkat === 'eselon3' ? 'arahan.bidang' : 'tim.bagi'), 'pengingat');
            $n++;
        }

        return $this->catat('pengingat_'.$tingkat, "$n pejabat diingatkan");
    }

    public function pengingatSiap(): string
    {
        $sudah = Siap::where('tanggal', today()->toDateString())->pluck('user_id');
        $n = 0;
        foreach ($this->eval->penerima()->whereNotIn('id', $sudah) as $u) {
            Notifikasi::create(['user_id' => $u->id, 'jenis' => 'pengingat', 'judul' => 'Pengingat SIAP', 'isi' => 'Tekan SIAP sebelum '.Jam::teks('batas_siap').'.', 'url' => route('beranda')]);
            $n++;
        }

        return $this->catat('pengingat_siap', "$n pegawai diingatkan");
    }

    public function pengingatLaporan(): string
    {
        $sudah = Laporan::where('tanggal', today()->toDateString())->distinct()->pluck('user_id');
        $n = 0;
        foreach ($this->eval->penerima()->filter(fn ($u) => ! $u->jabatan->isPejabat())->whereNotIn('id', $sudah) as $u) {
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
        $n = $this->tugas->bawaKeBesok(now());
        $this->eval->hitungRekap(now());

        return $this->catat('tutup', "$n tugas terbawa ke hari kerja berikutnya");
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
            'pengingat_eselon3' => ['Pengingat Eselon III', '07.45', 'pengingatArahan:eselon3'],
            'pengingat_eselon4' => ['Pengingat Eselon IV / Ketua Tim', '08.15', 'pengingatArahan:eselon4'],
            'pengingat_siap' => ['Pengingat SIAP', '08.30', 'pengingatSiap'],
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
