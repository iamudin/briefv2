<?php

namespace App\Services;

use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\User;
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
     * Arahan otomatis pada jam batas tingkatnya (lihat ArahanService::otomatis): Kepala Dinas yang belum
     * mengirim arahan → arahan umum otomatis; Eselon III / IV yang belum memberi tugas → arahan atasan
     * diteruskan ke bawahan dan tercatat tidak tepat waktu (kecuali bebas tugas).
     */
    public function arahanOtomatis(string $tingkat): string
    {
        $kunci = 'arahan_'.$tingkat;
        if (! Jam::hariKerja(now())) {
            return $this->catat($kunci, 'bukan hari kerja');
        }
        $n = app(ArahanService::class)->otomatis($tingkat);

        return $this->catat($kunci, $n ? "$n arahan dikirim otomatis" : 'semua sudah mengirim arahan');
    }

    /**
     * Pengingat 15 menit sebelum batas memberi tugas (Eselon III / JF Madya dan Eselon IV / Ketua Tim)
     * kepada pejabat yang sama sekali belum mengirim arahan / tugas hari ini. Pemegang yang bebas tugas
     * (tanpa Plh) dilewati; tiap jabatan diingatkan sekali sehari. Dikirim di aplikasi dan WhatsApp.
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
        $sudahKirim = Arahan::where('tanggal', $hari)->pluck('pengirim_jabatan_id');
        $sudahDiingat = Notifikasi::where('jenis', 'pengingat_bagi')->where('created_at', '>=', today())->pluck('jabatan_id');
        $n = 0;
        foreach (Jabatan::whereIn('jenjang', $jenjang)->where('aktif', true)->whereNotIn('id', $sudahKirim)->whereNotIn('id', $sudahDiingat)->with('pegawai', 'plh')->get() as $j) {
            if (! $j->pelaksana() || $j->bebasTugasHariIni()) {
                continue;
            }
            Notifikasi::kirim($j, null, 'Segera beri tugas ke bawahan',
                "Batas memberi tugas pukul {$batas->format('H.i')}. Anda belum mengirim arahan atau tugas hari ini. Lewat batas, arahan atasan diteruskan otomatis ke bawahan dan tercatat tidak tepat waktu.",
                route('tim.bagi'), 'pengingat_bagi');
            $n++;
        }

        return $this->catat($kunci, "$n pejabat diingatkan");
    }

    /**
     * Pengingat SIAP 15 menit sebelum batas SIAP kepada semua pegawai yang bertugas (tidak bebas tugas)
     * dan belum menekan SIAP. Dikirim di aplikasi dan WhatsApp; tiap pegawai sekali sehari.
     */
    public function pengingatSiap(): string
    {
        if (! Jam::hariKerja(now())) {
            return $this->catat('pengingat_siap', 'bukan hari kerja');
        }
        $hari = today()->toDateString();
        $sudahSiap = Siap::where('tanggal', $hari)->pluck('user_id');
        $sudahDiingat = Notifikasi::where('jenis', 'pengingat_siap')->where('created_at', '>=', today())->pluck('user_id');
        $batas = Siap::batas();
        $n = 0;
        foreach ($this->eval->penerimaBertugas(null, today())->whereNotIn('id', $sudahSiap)->whereNotIn('id', $sudahDiingat) as $u) {
            Notifikasi::create(['user_id' => $u->id, 'jenis' => 'pengingat_siap', 'judul' => 'Segera tekan SIAP',
                'isi' => 'Batas SIAP pukul '.$batas->format('H.i').'. Buka Hari Ini lalu tekan SIAP.', 'url' => route('hari-ini')]);
            $n++;
        }

        return $this->catat('pengingat_siap', "$n pegawai diingatkan");
    }

    /** Menit sebelum tenggat tugas saat pengingat laporan dikirim. */
    public const MENIT_PENGINGAT_TENGGAT = 15;

    /**
     * Pengingat laporan per tenggat tugas (dicek tiap menit): 15 menit sebelum tenggat, tugas hari ini yang belum
     * dilaporkan (atau dikembalikan untuk diperbaiki) dengan tenggat yang sama dirangkum menjadi SATU notifikasi
     * per orang. Mis. tugas A–D bertenggat 15.00 → satu pengingat 14.45; tugas khusus bertenggat 14.00 → pengingat
     * sendiri 13.45. Staf → ke user, pejabat → ke jabatan (pemegang + Plh). Tiap tugas diingatkan sekali
     * (tugas.pengingat_lapor_at); pegawai bebas tugas dilewati. Dikirim di aplikasi dan WhatsApp.
     */
    public function pengingatTenggat(): string
    {
        if (! Jam::hariKerja(now())) {
            return $this->catat('pengingat_tenggat', 'bukan hari kerja');
        }
        $hari = today()->toDateString();
        $tugas = Tugas::where('tanggal', $hari)->whereIn('status', ['baru', 'dikembalikan'])->aktif()
            ->whereNull('pengingat_lapor_at')->whereNotNull('tenggat')
            ->orderBy('id')->get(['id', 'judul', 'tenggat', 'pic_user_id', 'pic_jabatan_id'])
            ->filter(function ($t) {
                $batas = Jam::pada($t->tenggat);

                return now()->gte($batas->copy()->subMinutes(self::MENIT_PENGINGAT_TENGGAT)) && now()->lt($batas);
            });
        if ($tugas->isEmpty()) {
            return $this->catat('pengingat_tenggat', 'tidak ada tugas mendekati tenggat');
        }

        $bebas = BebasTugas::userIdsPada($hari);
        $users = User::whereIn('id', $tugas->pluck('pic_user_id')->filter()->unique())->where('aktif', true)->get()->keyBy('id');
        $jabatan = Jabatan::whereIn('id', $tugas->whereNull('pic_user_id')->pluck('pic_jabatan_id')->unique())->with('pegawai', 'plh')->get()->keyBy('id');
        $n = 0;
        foreach ($tugas->groupBy(fn ($t) => ($t->pic_user_id ? 'u'.$t->pic_user_id : 'j'.$t->pic_jabatan_id).'|'.str_replace(':', '.', $t->tenggat)) as $grup) {
            $t0 = $grup->first();
            $user = $t0->pic_user_id ? ($users[$t0->pic_user_id] ?? null) : null;
            $jab = $t0->pic_user_id ? null : ($jabatan[$t0->pic_jabatan_id] ?? null);
            if ($t0->pic_user_id ? (! $user || $bebas->contains($user->id)) : (! $jab?->pelaksana() || $jab->bebasTugasHariIni())) {
                continue;
            }
            $tenggat = Jam::pada($t0->tenggat)->format('H.i');
            $judul = $grup->take(5)->map(fn ($t) => str($t->judul)->limit(60)->toString())->implode('; ').($grup->count() > 5 ? ' dan '.($grup->count() - 5).' lainnya' : '');
            Notifikasi::kirim($jab, $user, 'Segera laporkan tugas · tenggat '.$tenggat,
                $grup->count().' tugas bertenggat '.$tenggat.' belum dilaporkan: '.$judul.'. Laporkan hasilnya (tuntas, sebagian, atau ada kendala) sebelum '.$tenggat.'.',
                $grup->count() === 1 ? route('lapor', $t0->id) : route('hari-ini'), 'pengingat_laporan');
            Tugas::whereKey($grup->pluck('id'))->update(['pengingat_lapor_at' => now()]);
            $n++;
        }

        return $this->catat('pengingat_tenggat', "$n pengingat dikirim untuk {$tugas->count()} tugas");
    }

    /**
     * Pengingat 15 menit sebelum batas laporan staf bagi staf bertugas yang hari ini tidak punya tugas dan belum
     * mengirim laporan apa pun (yang punya tugas sudah diingatkan per tenggat tugasnya). Sekali sehari.
     */
    public function pengingatTanpaLaporan(): string
    {
        if (! Jam::hariKerja(now())) {
            return $this->catat('pengingat_laporan', 'bukan hari kerja');
        }
        $hari = today()->toDateString();
        $punyaTugas = Tugas::where('tanggal', $hari)->where('status', '!=', 'batal')->whereNotNull('pic_user_id')->distinct()->pluck('pic_user_id');
        $sudahLapor = Laporan::where('tanggal', $hari)->distinct()->pluck('user_id');
        $sudahDiingat = Notifikasi::where('jenis', 'pengingat_laporan')->where('created_at', '>=', today())->whereNotNull('user_id')->pluck('user_id');
        $batas = Jam::batas('batas_laporan');
        $n = 0;
        foreach ($this->eval->penerimaBertugas(null, today())->filter(fn ($u) => ! $u->jabatan->isPejabat())
            ->whereNotIn('id', $punyaTugas)->whereNotIn('id', $sudahLapor)->whereNotIn('id', $sudahDiingat) as $u) {
            Notifikasi::kirim(null, $u, 'Segera kirim laporan', 'Anda belum mengirim laporan hari ini. Batas laporan pukul '.$batas->format('H.i').'; laporkan pekerjaan dari tupoksi Anda.', route('lapor'), 'pengingat_laporan');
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

    /**
     * Daftar proses: [label, jadwal, metode]. Jadwal "jam.x" mengikuti Jam & Target,
     * "jam.x-15" berarti 15 menit sebelum jam itu, selain itu jam tetap / keterangan.
     */
    public static function daftar(): array
    {
        return [
            'terbit' => ['Terbitkan tugas rutin', 'jam.terbit_rutin', 'terbitRutin'],
            'arahan_kadis' => ['Arahan umum otomatis bila Kepala Dinas belum mengirim', 'jam.batas_kadis', 'arahanOtomatis:kadis'],
            'pengingat_eselon3' => ['Pengingat belum memberi tugas · Eselon III / JF Madya (aplikasi + WhatsApp)', 'jam.batas_eselon3-15', 'pengingatArahan:eselon3'],
            'arahan_eselon3' => ['Teruskan arahan otomatis · Eselon III / JF Madya yang belum memberi tugas', 'jam.batas_eselon3', 'arahanOtomatis:eselon3'],
            'pengingat_siap' => ['Pengingat SIAP (aplikasi + WhatsApp)', 'jam.batas_siap-15', 'pengingatSiap'],
            'pengingat_eselon4' => ['Pengingat belum memberi tugas · Eselon IV / Ketua Tim (aplikasi + WhatsApp)', 'jam.batas_eselon4-15', 'pengingatArahan:eselon4'],
            'arahan_eselon4' => ['Teruskan arahan otomatis · Eselon IV / Ketua Tim yang belum memberi tugas', 'jam.batas_eselon4', 'arahanOtomatis:eselon4'],
            'prioritas' => ['Cek instruksi prioritas lewat batas', 'tiap 10 menit', 'cekPrioritas'],
            'pengingat_tenggat' => ['Pengingat laporan 15 menit sebelum tenggat tugas, dirangkum per orang per tenggat (aplikasi + WhatsApp)', 'tiap menit', 'pengingatTenggat'],
            'pengingat_laporan' => ['Pengingat staf tanpa tugas yang belum melapor sama sekali (aplikasi + WhatsApp)', 'jam.batas_laporan-15', 'pengingatTanpaLaporan'],
            'evaluasi' => ['Evaluasi harian & kunci indikator', 'jam.batas_verifikasi', 'evaluasiHarian'],
            'tutup' => ['Tutup hari: bawa tugas tertunda', '23.00', 'tutupHari'],
            'retensi' => ['Retensi koordinat lokasi', '01.00', 'retensiLokasi'],
        ];
    }

    /** Jam "HH.MM" untuk jadwal proses, atau null bila bukan jam tetap (mis. "tiap 10 menit"). */
    public static function jamJadwal(string $jadwal): ?string
    {
        if (preg_match('/^(jam\.[a-z0-9_]+)(?:-(\d+))?$/', $jadwal, $m)) {
            $jam = (string) (Pengaturan::get($m[1]) ?? '00.00');

            return isset($m[2]) ? Jam::kurangi($jam, (int) $m[2]) : $jam;
        }

        return preg_match('/^\d{2}\.\d{2}$/', $jadwal) ? $jadwal : null;
    }

    public function jalankan(string $kunci): string
    {
        [$label, $jam, $metode] = self::daftar()[$kunci];
        [$m, $arg] = array_pad(explode(':', $metode), 2, null);

        return $arg ? $this->{$m}($arg) : $this->{$m}();
    }
}
