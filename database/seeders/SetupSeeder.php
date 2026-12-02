<?php

namespace Database\Seeders;

use App\Models\ChecklistItem;
use App\Models\Jabatan;
use App\Models\SetupJabatan;

/**
 * Setup awal (F1–F6) contoh untuk 18 pejabat, dengan status bervariasi
 * seperti layar Progres Setup di prototipe.
 */
class SetupSeeder
{
    /** Butir tugas rutin per nama jabatan staf: [uraian, frekuensi, hari, output, tenggat] */
    public const BUTIR_STAF = [
        'Pelaksana Kepegawaian' => [['Pemutakhiran data kepegawaian', 'harian', null, 'Data terbarui', '14.00'], ['Rekap kehadiran dan kepatuhan BRIEF', 'harian', null, 'Rekap harian', '14.30']],
        'Pelaksana Umum & Rumah Tangga' => [['Pemeriksaan sarana dan prasarana kantor', 'harian', null, 'Checklist sarpras', '10.00'], ['Pengelolaan persediaan ATK', 'mingguan', 1, 'Laporan persediaan', '14.30']],
        'Arsiparis Ahli Pertama' => [['Distribusi dan pengarsipan surat masuk', 'harian', null, 'Surat terdistribusi', '11.00']],
        'Perencana Ahli Pertama' => [['Monitoring realisasi kegiatan', 'mingguan', 3, 'Catatan realisasi', '14.30'], ['Penyusunan bahan rencana kerja', 'kondisional', null, 'Draf renja', '14.30']],
        'Pengelola Keuangan' => [['Verifikasi dokumen pertanggungjawaban', 'harian', null, 'SPJ terverifikasi', '14.00']],
        'Bendahara Pengeluaran' => [['Pembukuan transaksi harian', 'harian', null, 'Buku kas umum', '14.30']],
        'Pelaksana Administrasi Keuangan' => [['Pengarsipan dokumen keuangan', 'harian', null, 'Arsip SPJ', '14.30']],
        'Analis Kebijakan Ahli Pertama' => [['Penyusunan bahan laporan kinerja', 'mingguan', 4, 'Draf laporan', '14.30'], ['Analisis capaian indikator kinerja', 'kondisional', null, 'Catatan analisis', '14.30']],
        'Pelaksana Pelaporan' => [['Kompilasi data capaian bidang', 'harian', null, 'Tabel capaian', '14.00']],
        'Analis Perizinan' => [['Verifikasi kelengkapan berkas permohonan', 'harian', null, 'Berkas terverifikasi', '10.00'], ['Layani konsultasi perizinan di loket MPP', 'harian', null, 'Daftar konsultasi', '14.30'], ['Susun draf telaahan untuk penerbitan izin', 'kondisional', null, 'Draf telaahan', '14.30'], ['Pantau dan tindak lanjuti berkas mendekati SLA', 'kondisional', null, 'Daftar tindak lanjut', '13.00'], ['Rekap capaian layanan perizinan', 'mingguan', 5, 'Rekap capaian', '14.30']],
        'Penata Perizinan Ahli Pertama' => [['Periksa kesesuaian KBLI dan persyaratan dasar', 'harian', null, 'Catatan pemeriksaan', '13.00'], ['Susun draf telaahan izin', 'kondisional', null, 'Draf telaahan', '14.30']],
        'Pelaksana Verifikasi Berkas' => [['Verifikasi berkas permohonan masuk', 'harian', null, 'Berkas terverifikasi', '11.00'], ['Hubungi pemohon berkas tidak lengkap', 'kondisional', null, 'Daftar respons', '13.00']],
        'Administrasi Perizinan (Non-ASN)' => [['Input register permohonan', 'harian', null, 'Register terisi', '12.00'], ['Rekap capaian layanan tim', 'mingguan', 5, 'Rekap capaian', '14.30']],
        'Pelaksana Front Office' => [['Layani pemohon di loket MPP', 'harian', null, 'Jumlah pemohon terlayani', '14.30'], ['Rekap antrean dan waktu layanan', 'harian', null, 'Rekap antrean', '14.30']],
        'Petugas Informasi MPP' => [['Layanan informasi dan pengaduan langsung', 'harian', null, 'Log layanan informasi', '14.30'], ['Survei kepuasan pemohon', 'mingguan', 5, 'Data IKM', '14.30']],
        'Pelaksana Kajian Perizinan' => [['Kajian standar pelayanan perizinan', 'mingguan', 2, 'Catatan kajian', '14.30']],
        'Penata Kelola PM Ahli Pertama' => [['Pantau kepatuhan LKPM perusahaan', 'harian', null, 'Daftar tindak lanjut', '14.00'], ['Analisis realisasi investasi', 'mingguan', 4, 'Catatan analisis', '14.30']],
        'Pelaksana LKPM' => [['Hubungi perusahaan belum lapor LKPM', 'harian', null, 'Log komunikasi', '13.00']],
        'Pelaksana Promosi Investasi' => [['Pemutakhiran profil peluang investasi', 'mingguan', 2, 'Profil terbarui', '14.30'], ['Pengelolaan konten promosi', 'harian', null, 'Konten terbit', '14.30']],
        'Pengawas PM Ahli Pertama' => [['Penyusunan jadwal pengawasan lapangan', 'mingguan', 1, 'Jadwal pengawasan', '14.30'], ['Verifikasi lapangan perusahaan', 'kondisional', null, 'Berita acara', '14.30']],
        'Pelaksana Pengawasan' => [['Pengumpulan data pengawasan', 'harian', null, 'Data pengawasan', '14.30']],
        'Pelaksana Fasilitasi Usaha' => [['Fasilitasi permasalahan pelaku usaha', 'harian', null, 'Catatan fasilitasi', '14.30']],
        'Pengelola Pengaduan' => [['Tindak lanjut pengaduan masuk', 'harian', null, 'Pengaduan ditindaklanjuti', '13.00'], ['Rekap pengaduan mingguan', 'mingguan', 5, 'Rekap pengaduan', '14.30']],
        'Pranata Komputer Ahli Pertama' => [['Pemeliharaan sistem dan jaringan', 'harian', null, 'Log pemeliharaan', '14.30'], ['Pencadangan data aplikasi', 'mingguan', 5, 'Berkas cadangan', '14.30']],
        'Pengelola Data' => [['Validasi data perizinan harian', 'harian', null, 'Data tervalidasi', '14.00']],
    ];

    /** Fungsi dan RHK per pejabat kunci. */
    public const PROFIL = [
        'SEK' => ['Mengoordinasikan urusan umum, kepegawaian, perencanaan, keuangan, dan pelaporan kinerja dinas.', [['Meningkatnya akuntabilitas kinerja dinas', 'Terlaksananya pelaporan kinerja tepat waktu', 'Laporan tepat waktu', '100%'], ['Meningkatnya kualitas tata kelola', 'Terkendalinya realisasi anggaran', 'Deviasi realisasi', '≤ 5%']]],
        'KB_PEL' => ['Menyelenggarakan pelayanan perizinan berusaha dan non-berusaha serta pengelolaan layanan Mal Pelayanan Publik.', [['Meningkatnya kualitas pelayanan perizinan', 'Terselesaikannya izin sesuai SLA', 'Izin selesai dalam SLA', '≥ 95%'], ['Meningkatnya kepuasan masyarakat', 'Meningkatnya kepuasan layanan MPP', 'Nilai IKM', '≥ 85']]],
        'KB_PM' => ['Menyelenggarakan promosi, kerja sama, dan percepatan realisasi penanaman modal.', [['Meningkatnya realisasi investasi daerah', 'Meningkatnya minat investasi', 'Calon investor difasilitasi', '≥ 5/bulan']]],
        'KB_PNG' => ['Menyelenggarakan pengawasan, pengendalian, dan fasilitasi pelaksanaan penanaman modal.', [['Meningkatnya kepatuhan pelaku usaha', 'Terlaksananya pengawasan penanaman modal', 'Perusahaan diawasi', '≥ 20/bulan']]],
        'KB_DAT' => ['Menyelenggarakan pengelolaan data, sistem informasi, dan penanganan pengaduan.', [['Meningkatnya kualitas pelayanan publik', 'Tertanganinya pengaduan tepat waktu', 'Pengaduan selesai ≤ 5 hari', '≥ 90%']]],
        'MD_PM' => ['Merumuskan dan mengendalikan kegiatan percepatan realisasi investasi dan kepatuhan LKPM.', [['Meningkatnya realisasi investasi daerah', 'Meningkatnya kepatuhan laporan LKPM', 'Perusahaan melapor', '≥ 80%']]],
        'MD_PEL' => ['Melakukan kajian dan perumusan standar pelayanan perizinan.', [['Meningkatnya kualitas pelayanan perizinan', 'Tersusunnya kajian standar pelayanan', 'Kajian selesai', '1/bulan']]],
    ];

    public function run(StrukturSeeder $s): void
    {
        $j = $s->jab;
        // status: ok, wait, fill, none
        $status = [
            'SEK' => 'ok', 'KB_PEL' => 'ok', 'KB_PM' => 'ok', 'KB_PNG' => 'wait', 'KB_DAT' => 'fill', 'MD_PM' => 'ok', 'MD_PEL' => 'wait',
            'KS_UM' => 'ok', 'KS_PK' => 'ok',
            'KT_BER' => 'ok', 'KT_NON' => 'ok', 'KT_FO' => 'ok', 'KT_LKPM' => 'ok', 'KT_PRO' => 'wait', 'KT_AWS' => 'fill',
            'KT_ADU' => 'fill', 'KT_SIS' => 'none', 'KT_EVA' => 'none', 'KT_FAS' => 'ok',
        ];

        foreach ($status as $key => $st) {
            if ($st === 'none') {
                continue;
            }
            $jab = $j[$key];
            $atasan = $jab->atasan;
            $holder = $jab->pemegang();
            $approver = $atasan?->pemegang();
            $profil = self::PROFIL[$key] ?? null;

            $setup = SetupJabatan::create([
                'jabatan_id' => $jab->id,
                'versi' => 1,
                'status' => match ($st) {
                    'ok' => 'disetujui', 'wait' => 'diajukan', default => 'draf'
                },
                'langkah' => $st === 'fill' ? 3 : 6,
                'dasar_penetapan' => 'Perbup Bengkalis tentang SOTK DPMPTSP · SK penempatan No. 821/'.rand(100, 999),
                'bawahan_ids' => $jab->bawahan()->pluck('id')->all(),
                'tim_kerja' => $jab->nama_tim ? [['nama' => $jab->nama_tim, 'anggota' => $jab->stafLangsung()->count()]] : [],
                'fungsi' => $profil[0] ?? 'Melaksanakan tugas '.strtolower($jab->nama).' sesuai Anjab/ABK.',
                'plh_user_id' => $jab->bawahan()->first()?->pegawai()->first()?->id,
                'auto_terbit' => true,
                'diisi_oleh' => $holder?->id,
                'diajukan_at' => in_array($st, ['ok', 'wait']) ? now()->subDays(rand(15, 25)) : null,
                'penyetuju_jabatan_id' => $st === 'ok' ? $atasan?->id : null,
                'penyetuju_user_id' => $st === 'ok' ? $approver?->id : null,
                'disetujui_at' => $st === 'ok' ? now()->subDays(rand(10, 14)) : null,
            ]);

            // RHK
            $rhk = $profil[1] ?? [[
                'Terselesaikannya tugas '.strtolower($atasan?->nama ?? 'dinas'),
                'Terlaksananya tugas '.strtolower($jab->nama_tim ?? $jab->nama).' tepat waktu',
                'Tugas tim tuntas tepat waktu', '≥ 85%',
            ]];
            foreach ($rhk as $n => [$a, $b, $ind, $tgt]) {
                $setup->rhks()->create(['kode' => (string) ($n + 1), 'rhk_atasan' => $a, 'rhk_saya' => $b, 'indikator' => $ind, 'target_bulanan' => $tgt]);
            }

            // Butir tugas rutin
            $urut = 0;
            foreach ($jab->bawahan()->get() as $b) {
                if ($b->isPejabat()) {
                    // Eselon III -> butir untuk Kasubbag/Ketua Tim
                    $setup->butir()->create([
                        'uraian' => 'Pantau capaian harian '.($b->nama_tim ?? $b->nama),
                        'frekuensi' => 'harian', 'output' => 'Catatan capaian tim', 'pic_jabatan_id' => $b->id,
                        'kode_rhk' => '1', 'tenggat' => '14.30', 'urutan' => $urut++,
                    ]);
                    $setup->butir()->create([
                        'uraian' => 'Laporan kemajuan mingguan '.($b->nama_tim ?? $b->nama),
                        'frekuensi' => 'mingguan', 'hari' => 5, 'output' => 'Laporan mingguan', 'pic_jabatan_id' => $b->id,
                        'kode_rhk' => '1', 'tenggat' => '09.30', 'urutan' => $urut++,
                    ]);
                } elseif (isset(self::BUTIR_STAF[$b->nama])) {
                    foreach (self::BUTIR_STAF[$b->nama] as [$uraian, $frek, $hari, $output, $tenggat]) {
                        $setup->butir()->create([
                            'uraian' => $uraian, 'frekuensi' => $frek, 'hari' => $hari, 'output' => $output,
                            'pic_jabatan_id' => $b->id, 'kode_rhk' => '1', 'tenggat' => $tenggat, 'urutan' => $urut++,
                        ]);
                    }
                }
            }
        }

        // Checklist tim pendukung
        $cek = [
            'Satpam' => [['Buka dan cek pintu layanan', '07.30'], ['Pastikan CCTV dan alarm berfungsi', '07.45'], ['Atur parkir pengunjung', '08.00'], ['Patroli keliling gedung', '11.00'], ['Kunci dan periksa ruangan sore', '16.00']],
            'Cleaning Service' => [['Bersihkan ruang tunggu dan meja layanan', '07.45'], ['Cek kebersihan toilet pengunjung', '08.00'], ['Isi air minum dan tisu ruang tunggu', '08.00'], ['Rapikan ruang rapat', '09.30']],
            'Pengemudi' => [['Cek kondisi kendaraan dinas', '07.30'], ['Isi buku perjalanan dinas', '15.30']],
        ];
        foreach ($cek as $nama => $items) {
            $jab = Jabatan::where('nama', $nama)->where('jenjang', 'pendukung')->first();
            foreach ($items as $n => [$uraian, $batas]) {
                ChecklistItem::create(['jabatan_id' => $jab->id, 'uraian' => $uraian, 'batas' => $batas, 'urutan' => $n]);
            }
        }
    }
}
