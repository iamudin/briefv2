<?php

namespace Database\Seeders;

use App\Models\Arahan;
use App\Models\ChecklistCentang;
use App\Models\ChecklistItem;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\KelompokPembinaan;
use App\Models\LokasiKerja;
use App\Models\PesanLangsung;
use App\Models\PesanPendukung;
use App\Models\RekapHarian;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\User;
use App\Services\EvaluasiService;
use App\Services\TugasService;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Riwayat contoh 30 hari kerja + kondisi hari ini (sampai sekitar pukul 10.30),
 * agar dashboard harian/mingguan/bulanan dan profil pegawai punya data.
 */
class RiwayatSeeder
{
    protected array $profil = [];

    protected array $lokasi = [];

    protected array $demoKosong = ['staf@brief.test', 'satpam@brief.test', 'ketua.berusaha@brief.test'];

    public function run(StrukturSeeder $s): void
    {
        mt_srand(2610);
        $tugasSvc = app(TugasService::class);
        $eval = app(EvaluasiService::class);
        $this->lokasi = LokasiKerja::all()->all();

        $users = User::where('aktif', true)->whereNotNull('jabatan_id')->with('jabatan')->get();
        foreach ($users as $u) {
            $r = mt_rand(80, 99) / 100;
            $slope = 0;
            $flag = '';
            $x = mt_rand(1, 100);
            if ($x <= 6) {
                $r = mt_rand(76, 86) / 100;
                $slope = -0.012; // menurun
                $flag = 'turun';
            } elseif ($x <= 12) {
                $r = mt_rand(64, 74) / 100;
                $slope = 0.008; // membaik
            } elseif ($x <= 22) {
                $flag = 'beban';
                $r = mt_rand(90, 99) / 100;
            }
            if ($u->jabatan->jenjang->value === 'pendukung') {
                $r = max($r, 0.9);
            }
            $this->profil[$u->id] = ['r' => $r, 'slope' => $slope, 'flag' => $flag];
        }

        $hari = [];
        $t = now()->subDay();
        while (count($hari) < 30) {
            if (! $t->isWeekend()) {
                $hari[] = $t->copy();
            }
            $t = $t->subDay();
        }
        $hari = array_reverse($hari);

        $jabArahan = Jabatan::whereIn('jenjang', ['kadis', 'eselon3', 'jf_madya', 'eselon4', 'jf_muda'])->get();
        $telat = ['KB_PNG' => 40, 'KB_DAT' => 55, 'KT_PRO' => 40, 'KT_AWS' => 30, 'KT_ADU' => 35];
        $telatId = collect($telat)->mapWithKeys(fn ($v, $k) => [$s->jab[$k]->id => $v])->all();

        foreach ($hari as $idx => $d) {
            DB::transaction(function () use ($d, $idx, $users, $jabArahan, $telatId, $tugasSvc, $s) {
                $this->arahanHari($d, $jabArahan, $telatId, $s);
                $tugasSvc->terbitkanRutin($d);
                $this->tugasAtasan($d, $users);
                $this->siapDanLaporan($d, $idx, $users, Jam::pada('23.00', $d));
            });
            $eval->hitungRekap($d);
        }

        $this->hariIni($s, $users, $jabArahan, $tugasSvc);
        $eval->hitungRekap(now());
        $this->pembinaan($s, $hari);
    }

    protected function waktu(CarbonInterface $d, string $jam, int $jitterMenit): CarbonInterface
    {
        return Jam::pada($jam, $d)->addMinutes(mt_rand(-$jitterMenit, $jitterMenit))->addSeconds(mt_rand(0, 59));
    }

    protected function arahanHari(CarbonInterface $d, $jabArahan, array $telatId, StrukturSeeder $s, ?array $lewati = null): void
    {
        $isiKadis = [
            'Pekan ini fokus kita: tidak ada izin yang lewat SLA dan kepatuhan LKPM TW III. Layani pemohon dengan cepat dan ramah.',
            'Pastikan seluruh loket MPP buka tepat waktu dan berkas masuk diverifikasi di hari yang sama.',
            'Utamakan penyelesaian pengaduan yang sudah lebih dari 3 hari. Lapor dengan bukti.',
            'Persiapkan bahan evaluasi kinerja triwulan. Setiap tim pastikan data capaian mutakhir.',
        ];
        $kadis = null;
        foreach ($jabArahan->sortBy(fn ($j) => $j->jenjang->level()) as $j) {
            if ($lewati !== null && in_array($j->id, $lewati)) {
                continue;
            }
            $holder = $j->pemegang();
            if (! $holder) {
                continue;
            }
            $tingkat = $j->jenjang->tingkatArahan();
            $batas = Jam::batasArahan($tingkat, $d);
            $p = $telatId[$j->id] ?? ($tingkat === 'kadis' ? 4 : 8);
            $late = mt_rand(1, 100) <= $p;
            $kirim = $late ? $batas->copy()->addMinutes(mt_rand(2, 25)) : $batas->copy()->subMinutes(mt_rand(3, 25));
            $kirim = $kirim->addSeconds(mt_rand(0, 59));
            $isi = match ($tingkat) {
                'kadis' => $isiKadis[mt_rand(0, count($isiKadis) - 1)],
                'eselon3' => 'Turunkan arahan Kadis ke setiap tim: '.collect($j->pejabatBawahan())->pluck('nama_tim')->filter()->take(2)->implode(' dan ').' selesaikan prioritas sebelum 11.30, sisanya tugas rutin.',
                default => 'Bagi habis tugas hari ini. Prioritaskan berkas mendekati SLA, lapor dengan bukti sebelum 14.30.',
            };
            $arahan = Arahan::create([
                'tanggal' => $d->toDateString(), 'tingkat' => $tingkat, 'pengirim_jabatan_id' => $j->id,
                'pengirim_user_id' => $holder->id, 'induk_id' => $tingkat === 'kadis' ? null : Arahan::where('tanggal', $d->toDateString())->where('pengirim_jabatan_id', $j->atasan_id)->value('id'),
                'isi' => $isi, 'dikirim_at' => $kirim, 'batas_at' => $batas, 'terlambat' => $kirim->gt($batas),
            ]);
            if ($tingkat === 'kadis') {
                $kadis = $arahan;
                $n = mt_rand(0, 2);
                $tujuan = Jabatan::whereIn('jenjang', ['eselon3', 'jf_madya'])->inRandomOrder()->limit($n)->get();
                $contoh = ['Tuntaskan berkas izin yang sudah lewat SLA hari ini.', 'Hubungi perusahaan prioritas yang belum lapor LKPM.', 'Siapkan bahan paparan realisasi investasi untuk rapat Bupati.', 'Selesaikan pengaduan masyarakat yang tertunda lebih dari 3 hari.'];
                foreach ($tujuan as $tj) {
                    $batasTanggap = $kirim->copy()->addMinutes(30);
                    $tanggap = $kirim->copy()->addMinutes(mt_rand(5, 42));
                    InstruksiPrioritas::create([
                        'arahan_id' => $arahan->id, 'isi' => $contoh[mt_rand(0, 3)], 'tujuan_jabatan_id' => $tj->id,
                        'tenggat' => ['12.00', '14.30', '15.00'][mt_rand(0, 2)], 'batas_tanggap_at' => $batasTanggap,
                        'ditanggapi_at' => $tanggap, 'ditanggapi_user_id' => $tj->pemegang()?->id,
                        'tindak_lanjut' => mt_rand(1, 100) <= 85 ? 'Sudah ditindaklanjuti sesuai instruksi.' : null,
                        'tuntas_at' => null, 'status' => 'ditanggapi',
                    ]);
                }
                InstruksiPrioritas::where('arahan_id', $arahan->id)->whereNotNull('tindak_lanjut')->update(['status' => 'tuntas', 'tuntas_at' => Jam::pada('13.30', $d)]);
            }
        }
    }

    protected function tugasAtasan(CarbonInterface $d, $users): void
    {
        $judul = ['Selesaikan berkas lewat SLA', 'Telepon pemohon berkas tidak lengkap', 'Susun rekap permohonan pekan lalu', 'Siapkan bahan rapat evaluasi', 'Verifikasi data lapangan', 'Tindak lanjut pengaduan prioritas', 'Rapikan arsip digital tim', 'Koordinasi dengan OPD teknis'];
        $rows = [];
        foreach ($users as $u) {
            if ($u->jabatan->isPejabat() || $u->jabatan->jenjang->value === 'pendukung') {
                continue;
            }
            $pf = $this->profil[$u->id];
            $n = $pf['flag'] === 'beban' ? mt_rand(3, 5) : mt_rand(1, 2);
            for ($i = 0; $i < $n; $i++) {
                $rows[] = [
                    'tanggal' => $d->toDateString(), 'judul' => $judul[mt_rand(0, count($judul) - 1)], 'sumber' => 'atasan',
                    'output' => 'Hasil kerja terdokumentasi', 'tenggat' => ['10.00', '11.30', '13.00', '14.30'][mt_rand(0, 3)],
                    'pic_user_id' => $u->id, 'pic_jabatan_id' => $u->jabatan_id, 'pemberi_jabatan_id' => $u->jabatan->atasan_id,
                    'status' => 'baru', 'status_inisiatif' => null, 'disetujui_jabatan_id' => null,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            if (mt_rand(1, 100) <= 9) {
                $rows[] = [
                    'tanggal' => $d->toDateString(), 'judul' => ['Susun daftar pertanyaan pemohon yang sering muncul', 'Buat panduan singkat pengisian berkas', 'Rapikan template surat balasan', 'Usulkan perbaikan alur antrean'][mt_rand(0, 3)],
                    'sumber' => 'inisiatif', 'output' => 'Dokumen usulan', 'tenggat' => '14.30',
                    'pic_user_id' => $u->id, 'pic_jabatan_id' => $u->jabatan_id, 'pemberi_jabatan_id' => $u->jabatan->atasan_id,
                    'status' => 'baru', 'status_inisiatif' => 'disetujui', 'disetujui_jabatan_id' => $u->jabatan->atasan_id,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        foreach (array_chunk($rows, 200) as $c) {
            Tugas::insert($c);
        }
    }

    protected function siapDanLaporan(CarbonInterface $d, int $idx, $users, CarbonInterface $sampai, array $kecuali = []): void
    {
        $kantor = $this->lokasi[0];
        $siapRows = [];
        $siapOk = [];
        foreach ($users as $u) {
            if (in_array($u->email, $kecuali) || $u->jabatan->jenjang->value === 'kadis') {
                continue;
            }
            $pf = $this->profil[$u->id];
            $p = max(0.3, min(0.99, $pf['r'] + $pf['slope'] * ($idx - 15)));
            $this->profil[$u->id]['p'] = $p;
            if (mt_rand(1, 1000) > $p * 1000 + ($u->jabatan->isPejabat() ? 80 : 0)) {
                continue;
            }
            $w = Jam::pada('07.35', $d)->addMinutes(mt_rand(0, 68))->addSeconds(mt_rand(0, 59));
            if (mt_rand(1, 100) > $p * 100 + 10) {
                $w = Jam::pada('08.46', $d)->addMinutes(mt_rand(0, 40));
            }
            if ($w->gt($sampai)) {
                continue;
            }
            $x = mt_rand(1, 100);
            $dinas = $x <= 7;
            $luar = ! $dinas && $x <= 7 + 1 + (int) round((1 - $p) * 14);
            $lok = (mt_rand(1, 100) <= 25) ? $this->lokasi[1] : $kantor;
            if ($luar) {
                $jarak = mt_rand(900, 4200);
                [$lat, $lng] = $this->geser($kantor->lat, $kantor->lng, $jarak);
            } elseif ($dinas) {
                $jarak = mt_rand(1500, 9000);
                [$lat, $lng] = $this->geser($kantor->lat, $kantor->lng, $jarak);
            } else {
                $jarak = mt_rand(5, $lok->radius_m - 10);
                [$lat, $lng] = $this->geser($lok->lat, $lok->lng, $jarak);
            }
            $siapRows[] = [
                'user_id' => $u->id, 'jabatan_id' => $u->jabatan_id, 'tanggal' => $d->toDateString(), 'waktu' => $w,
                'lat' => $lat, 'lng' => $lng, 'akurasi_m' => mt_rand(5, 25), 'lokasi_kerja_id' => ($luar || $dinas) ? $kantor->id : $lok->id,
                'jarak_m' => $jarak, 'dalam_radius' => ! $luar && ! $dinas, 'dinas_luar' => $dinas,
                'tujuan_dinas_luar' => $dinas ? ['Dinas PUPR – koordinasi rekomendasi teknis', 'Kawasan industri – verifikasi lapangan', 'Kantor camat – sosialisasi perizinan'][mt_rand(0, 2)] : null,
                'terlambat' => $w->gt(Jam::pada('08.45', $d)), 'created_at' => now(), 'updated_at' => now(),
            ];
            $siapOk[$u->id] = true;
        }
        Siap::insert($siapRows);

        // Checklist pendukung
        $items = ChecklistItem::all()->groupBy('jabatan_id');
        $cek = [];
        foreach ($users as $u) {
            if ($u->jabatan->jenjang->value !== 'pendukung' || ! isset($siapOk[$u->id])) {
                continue;
            }
            foreach ($items[$u->jabatan_id] ?? [] as $it) {
                $w = Jam::pada($it->batas, $d)->subMinutes(mt_rand(-10, 25));
                if ($w->lte($sampai) && mt_rand(1, 100) <= 92) {
                    $cek[] = ['checklist_item_id' => $it->id, 'user_id' => $u->id, 'tanggal' => $d->toDateString(), 'dicentang_at' => $w, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        ChecklistCentang::insert($cek);

        // Laporan per tugas
        $holder = $users->filter(fn ($u) => $u->jabatan->isPejabat())->mapWithKeys(fn ($u) => [$u->jabatan_id => $u]);
        $tugas = Tugas::where('tanggal', $d->toDateString())->aktif()->where('status', 'baru')->get();
        $lapRows = [];
        foreach ($tugas as $t) {
            $u = $t->pic_user_id ? $users->firstWhere('id', $t->pic_user_id) : ($holder[$t->pic_jabatan_id] ?? null);
            if (! $u || ! isset($siapOk[$u->id]) || in_array($u->email, $kecuali)) {
                continue;
            }
            $p = $this->profil[$u->id]['p'] ?? 0.8;
            if (mt_rand(1, 100) > min(97, $p * 100 + 8)) {
                continue;
            }
            $tenggat = Jam::pada($t->tenggat, $d);
            $tepat = mt_rand(1, 100) <= min(96, $p * 100 + 8);
            $w = $tepat ? $tenggat->copy()->subMinutes(mt_rand(5, 150)) : $tenggat->copy()->addMinutes(mt_rand(5, 70));
            if ($w->lt(Jam::pada('08.50', $d))) {
                $w = Jam::pada('08.50', $d)->addMinutes(mt_rand(0, 30));
            }
            if ($w->gt($sampai)) {
                continue;
            }
            $x = mt_rand(1, 100);
            $hasil = $x <= 82 ? 'tuntas' : ($x <= 95 ? 'sebagian' : 'kendala');
            $bukti = mt_rand(1, 100) <= (int) (85 * $p) ? mt_rand(1, 3) : 0;
            $pejabat = $u->jabatan->isPejabat();
            $verif = $pejabat ? 'diterima' : ($sampai->hour >= 15 ? (mt_rand(1, 100) <= 92 ? 'diterima' : 'dikembalikan') : 'menunggu');
            $lapRows[] = [
                'tugas_id' => $t->id, 'user_id' => $u->id, 'jabatan_id' => $u->jabatan_id, 'tanggal' => $d->toDateString(),
                'status_hasil' => $hasil, 'hasil' => $hasil === 'tuntas' ? 'Pekerjaan selesai sesuai output.' : ($hasil === 'sebagian' ? 'Sebagian selesai, sisanya dilanjutkan besok.' : 'Terkendala data dari pihak terkait.'),
                'dilaporkan_at' => $w, 'lat' => $this->lokasi[0]->lat, 'lng' => $this->lokasi[0]->lng, 'akurasi_m' => 12,
                'lokasi_kerja_id' => $this->lokasi[0]->id, 'jarak_m' => mt_rand(5, 90), 'dalam_radius' => true, 'dinas_luar' => false,
                'jumlah_bukti' => $bukti, 'verifikasi' => $verif, 'tujuan_jabatan_id' => $u->jabatan->atasan_id,
                'verifikator_jabatan_id' => $verif !== 'menunggu' && ! $pejabat ? $u->jabatan->atasan_id : null,
                'diverifikasi_at' => $verif !== 'menunggu' && ! $pejabat ? Jam::pada('14.40', $d)->addMinutes(mt_rand(0, 19)) : null,
                'created_at' => now(), 'updated_at' => now(),
            ];
            $status = $verif === 'dikembalikan' ? 'dikembalikan' : ($verif === 'diterima' && $hasil === 'tuntas' ? 'tuntas' : ($hasil === 'tuntas' ? 'dilaporkan' : 'baru'));
            if ($verif === 'menunggu') {
                $status = 'dilaporkan';
            }
            $t->update([
                'status' => $status,
                'selesai_at' => $hasil === 'tuntas' ? $w : null,
                'tepat_waktu' => $hasil === 'tuntas' && $verif !== 'dikembalikan' ? $w->lte($tenggat) : null,
            ]);
        }
        foreach (array_chunk($lapRows, 200) as $c) {
            DB::table('laporans')->insert($c);
        }
    }

    protected function geser(float $lat, float $lng, int $meter): array
    {
        $sudut = deg2rad(mt_rand(0, 359));
        $dLat = ($meter * cos($sudut)) / 111320;
        $dLng = ($meter * sin($sudut)) / (111320 * cos(deg2rad($lat)));

        return [round($lat + $dLat, 7), round($lng + $dLng, 7)];
    }

    protected function hariIni(StrukturSeeder $s, $users, $jabArahan, TugasService $tugasSvc): void
    {
        $d = now()->copy();
        if ($d->isWeekend()) {
            return;
        }
        $j = $s->jab;
        DB::transaction(function () use ($d, $j, $users, $jabArahan, $tugasSvc, $s) {
            // Arahan: Kadis 07.08 dgn 2 prioritas; Kabid Data belum kirim; Ketua Tim Berusaha (demo) belum bagi tugas
            $lewati = [$j['KB_DAT']->id, $j['KT_BER']->id, $j['KT_ADU']->id];
            $this->arahanHari($d, $jabArahan, [$j['KB_PNG']->id => 100, $j['KT_PRO']->id => 100, $j['KT_AWS']->id => 100], $s, $lewati);
            $kadis = Arahan::where('tanggal', $d->toDateString())->where('tingkat', 'kadis')->first();
            $kadis->update(['isi' => 'Pekan ini fokus kita: tidak ada izin yang lewat SLA dan kepatuhan LKPM TW III. Layani pemohon dengan cepat dan ramah.', 'dikirim_at' => Jam::pada('07.08', $d), 'terlambat' => false]);
            $kadis->instruksi()->delete();
            $insPel = InstruksiPrioritas::create([
                'arahan_id' => $kadis->id, 'isi' => 'Tuntaskan 3 berkas izin yang sudah lewat SLA hari ini.', 'tujuan_jabatan_id' => $j['KB_PEL']->id,
                'tenggat' => '12.00', 'batas_tanggap_at' => Jam::pada('07.38', $d), 'ditanggapi_at' => Jam::pada('07.21', $d),
                'ditanggapi_user_id' => $j['KB_PEL']->pemegang()->id, 'status' => 'ditanggapi',
            ]);
            $insPm = InstruksiPrioritas::create([
                'arahan_id' => $kadis->id, 'isi' => 'Hubungi 12 perusahaan prioritas yang belum lapor LKPM TW III.', 'tujuan_jabatan_id' => $j['KB_PM']->id,
                'tenggat' => '14.30', 'batas_tanggap_at' => Jam::pada('07.38', $d), 'ditanggapi_at' => Jam::pada('07.44', $d),
                'ditanggapi_user_id' => $j['KB_PM']->pemegang()->id, 'status' => 'ditanggapi',
            ]);
            // Instruksi prioritas = tugas dari Kadis untuk jabatan tujuan; Kabid Pelayanan sudah meneruskannya ke Ketua Tim Berusaha
            $kadisUser = $j['KADIS']->pemegang();
            $tugasIns = fn ($ins, array $x) => Tugas::create([
                'tanggal' => $d->toDateString(), 'judul' => $ins->isi, 'keterangan' => $ins->isi, 'sumber' => 'prioritas', 'tenggat' => $ins->tenggat,
                'pic_jabatan_id' => $ins->tujuan_jabatan_id, 'pemberi_jabatan_id' => $j['KADIS']->id, 'pemberi_user_id' => $kadisUser->id,
                'arahan_id' => $kadis->id, 'instruksi_id' => $ins->id,
            ] + $x);
            $indukPel = $tugasIns($insPel, ['status' => 'dialihkan', 'selesai_at' => Jam::pada('07.55', $d), 'tepat_waktu' => true]);
            $tugasIns($insPm, ['status' => 'baru']);
            Arahan::where('tanggal', $d->toDateString())->where('pengirim_jabatan_id', $j['KB_PEL']->id)->update([
                'isi' => 'Tim Perizinan Berusaha selesaikan 3 berkas lewat SLA sebelum 11.30. Front Office MPP buka 4 loket tepat 08.00.',
                'dikirim_at' => Jam::pada('07.52', $d), 'terlambat' => false,
            ]);
            // Instruksi Kadis yang diteruskan Kabid Pelayanan ke Ketua Tim Berusaha (jabatan) — diturunkan ketua ke anggota
            Tugas::create([
                'tanggal' => $d->toDateString(), 'judul' => 'Selesaikan 3 berkas izin yang lewat SLA', 'sumber' => 'prioritas', 'output' => 'Izin terbit',
                'tenggat' => '11.30', 'pic_jabatan_id' => $j['KT_BER']->id, 'pemberi_jabatan_id' => $j['KB_PEL']->id,
                'pemberi_user_id' => $j['KB_PEL']->pemegang()->id, 'status' => 'baru', 'induk_id' => $indukPel->id,
                'arahan_id' => $kadis->id, 'instruksi_id' => $insPel->id,
            ]);
            PesanPendukung::create(['tanggal' => $d->toDateString(), 'isi' => 'Ada kunjungan tamu pukul 10.00. Pastikan ruang layanan rapi dan nyaman.', 'pengirim_jabatan_id' => $j['KADIS']->id, 'pengirim_user_id' => $j['KADIS']->pemegang()->id]);

            $tugasSvc->terbitkanRutin($d);
            $this->tugasAtasan($d, $users->reject(fn ($u) => $u->jabatan_id && $u->jabatan->atasan_id === $j['KT_BER']->id));
            // Tugas inisiatif menunggu persetujuan
            $staf = User::where('email', 'staf@brief.test')->first();
            Tugas::create([
                'tanggal' => $d->toDateString(), 'judul' => 'Susun daftar pertanyaan pemohon yang paling sering muncul', 'sumber' => 'inisiatif',
                'output' => 'Daftar FAQ', 'tenggat' => '14.30', 'pic_user_id' => $staf->id, 'pic_jabatan_id' => $staf->jabatan_id,
                'pemberi_jabatan_id' => $staf->jabatan->atasan_id, 'status' => 'baru', 'status_inisiatif' => 'menunggu',
            ]);
            $this->siapDanLaporan($d, 30, $users, now()->copy(), $this->demoKosong);
        });
    }

    protected function pembinaan(StrukturSeeder $s, array $hari): void
    {
        $kadis = $s->jab['KADIS'];
        $kadisUser = $kadis->pemegang();
        foreach ([$hari[9], $hari[19], $hari[27]] as $d) {
            $tp = RekapHarian::where('tanggal', $d->toDateString())->where('patuh', false)->with('user.jabatan')->get();
            if ($tp->isEmpty()) {
                continue;
            }
            $k = KelompokPembinaan::create([
                'tanggal' => $d->toDateString(), 'nama' => 'Pembinaan BRIEF '.$d->locale('id')->translatedFormat('j M'),
                'kanal' => 'panggilan', 'jadwal_at' => Jam::pada('15.30', $d),
                'pesan' => 'Bapak/Ibu diundang mengikuti pengarahan singkat Kepala Dinas tentang pelaksanaan tugas dan pelaporan di BRIEF.',
                'pembuat_jabatan_id' => $kadis->id, 'pembuat_user_id' => $kadisUser->id,
            ]);
            foreach ($tp as $r) {
                $k->anggota()->create(['user_id' => $r->user_id, 'jabatan_id' => $r->jabatan_id, 'kategori' => $r->kategori, 'hadir' => mt_rand(1, 100) <= 85]);
                PesanLangsung::create([
                    'jenis' => 'undangan', 'pengirim_jabatan_id' => $kadis->id, 'pengirim_user_id' => $kadisUser->id,
                    'penerima_user_id' => $r->user_id, 'kelompok_pembinaan_id' => $k->id, 'isi' => $k->pesan, 'kanal' => 'brief+wa',
                    'konteks' => 'Kelompok pembinaan '.$d->format('d/m'), 'created_at' => Jam::pada('15.10', $d), 'updated_at' => Jam::pada('15.10', $d),
                    'dibaca_at' => Jam::pada('15.20', $d),
                ]);
            }
        }

        // Teguran untuk yang berulang & dialog kinerja
        $ulang = RekapHarian::where('patuh', false)->where('tanggal', '>=', now()->subDays(14)->toDateString())
            ->select('user_id', DB::raw('count(*) as n'))->groupBy('user_id')->having('n', '>=', 3)->orderByDesc('n')->limit(6)->pluck('n', 'user_id');
        foreach ($ulang as $uid => $n) {
            $u = User::with('jabatan.atasan')->find($uid);
            $tgl = now()->subDays(mt_rand(2, 8))->setTime(15, 40);
            PesanLangsung::create([
                'jenis' => 'teguran', 'pengirim_jabatan_id' => $kadis->id, 'pengirim_user_id' => $kadisUser->id,
                'penerima_user_id' => $u->id, 'tembusan_jabatan_id' => $u->jabatan->atasan_id,
                'isi' => 'Bapak/Ibu '.$u->name.', dalam dua minggu terakhir tercatat '.$n.' kali tidak patuh di BRIEF. Mohon diperbaiki mulai besok dan sampaikan kendalanya kepada atasan langsung bila ada.',
                'kanal' => 'brief+wa', 'konteks' => 'Tidak patuh berulang', 'created_at' => $tgl, 'updated_at' => $tgl,
            ]);
            if ($n >= 4) {
                PesanLangsung::create([
                    'jenis' => 'dialog', 'pengirim_jabatan_id' => $kadis->id, 'pengirim_user_id' => $kadisUser->id,
                    'penerima_jabatan_id' => $u->jabatan->atasan_id, 'tembusan_jabatan_id' => null,
                    'isi' => 'Mohon lakukan dialog kinerja dengan '.$u->name.' ('.$u->jabatan->nama.') paling lambat 7 hari. Catat penyebab dan rencana perbaikan.',
                    'kanal' => 'brief', 'konteks' => 'Dialog kinerja: '.$u->name, 'tenggat' => $tgl->copy()->addDays(7)->toDateString(),
                    'created_at' => $tgl, 'updated_at' => $tgl,
                ]);
            }
        }
        // Teguran keterlambatan arahan untuk Kabid Pengendalian (melekat pada jabatan)
        $kp = $s->jab['KB_PNG'];
        PesanLangsung::create([
            'jenis' => 'teguran', 'pengirim_jabatan_id' => $kadis->id, 'pengirim_user_id' => $kadisUser->id,
            'penerima_jabatan_id' => $kp->id, 'isi' => 'Bapak/Ibu Kepala Bidang Pengendalian, arahan bidang terlambat 2 kali minggu ini. Ini berdampak pada tugas tim di bawah Bapak/Ibu. Mohon diperbaiki mulai besok.',
            'kanal' => 'brief+wa', 'konteks' => 'Arahan bidang terlambat', 'created_at' => now()->subDays(3)->setTime(15, 35), 'updated_at' => now()->subDays(3)->setTime(15, 35),
        ]);
    }
}
