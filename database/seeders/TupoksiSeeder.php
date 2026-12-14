<?php

namespace Database\Seeders;

use App\Models\ButirTugasRutin;
use App\Models\Jabatan;

/**
 * Tupoksi contoh per jabatan (seperti yang diisi admin di Master Data → Tupoksi), termasuk tim
 * pendukung, dan fungsi unit. Staf Tim Data & Sistem sengaja belum bertupoksi sebagai contoh.
 */
class TupoksiSeeder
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
        'Satpam' => [['Buka dan cek pintu layanan', 'harian', null, 'Pintu layanan siap', '07.30'], ['Pastikan CCTV dan alarm berfungsi', 'harian', null, 'CCTV dan alarm berfungsi', '07.45'], ['Atur parkir pengunjung', 'harian', null, 'Parkir tertib', '08.00'], ['Patroli keliling gedung', 'harian', null, 'Catatan patroli', '11.00'], ['Kunci dan periksa ruangan sore', 'harian', null, 'Ruangan terkunci', '16.00']],
        'Cleaning Service' => [['Bersihkan ruang tunggu dan meja layanan', 'harian', null, 'Ruang tunggu bersih', '07.45'], ['Cek kebersihan toilet pengunjung', 'harian', null, 'Toilet bersih', '08.00'], ['Isi air minum dan tisu ruang tunggu', 'harian', null, 'Air minum dan tisu tersedia', '08.00'], ['Rapikan ruang rapat', 'harian', null, 'Ruang rapat rapi', '09.30']],
        'Pengemudi' => [['Cek kondisi kendaraan dinas', 'harian', null, 'Kendaraan siap pakai', '07.30'], ['Isi buku perjalanan dinas', 'harian', null, 'Buku perjalanan terisi', '15.30']],
        'Pengelola Data' => [['Validasi data perizinan harian', 'harian', null, 'Data tervalidasi', '14.00']],
    ];

    /** Fungsi unit per pejabat kunci. */
    public const FUNGSI = [
        'SEK' => 'Mengoordinasikan urusan umum, kepegawaian, perencanaan, keuangan, dan pelaporan kinerja dinas.',
        'KB_PEL' => 'Menyelenggarakan pelayanan perizinan berusaha dan non-berusaha serta pengelolaan layanan Mal Pelayanan Publik.',
        'KB_PM' => 'Menyelenggarakan promosi, kerja sama, dan percepatan realisasi penanaman modal.',
        'KB_PNG' => 'Menyelenggarakan pengawasan, pengendalian, dan fasilitasi pelaksanaan penanaman modal.',
        'KB_DAT' => 'Menyelenggarakan pengelolaan data, sistem informasi, dan penanganan pengaduan.',
        'MD_PM' => 'Merumuskan dan mengendalikan kegiatan percepatan realisasi investasi dan kepatuhan LKPM.',
        'MD_PEL' => 'Melakukan kajian dan perumusan standar pelayanan perizinan.',
    ];

    public function run(StrukturSeeder $s): void
    {
        $j = $s->jab;
        foreach ($j as $key => $jab) {
            if ($jab->isPejabat() && $jab->atasan_id) {
                $jab->update(['fungsi' => self::FUNGSI[$key] ?? 'Melaksanakan tugas '.strtolower($jab->nama).' sesuai Anjab/ABK.']);
            }
        }

        foreach (Jabatan::whereNotNull('atasan_id')->orderBy('urutan')->get() as $jab) {
            if ($jab->atasan_id === $j['KT_SIS']->id) {
                continue;
            }
            $butir = match (true) {
                // Eselon IV / Ketua Tim
                $jab->jenjang->level() === 3 => [
                    ['Pantau capaian harian '.($jab->nama_tim ?? $jab->nama), 'harian', null, 'Catatan capaian tim', '14.30'],
                    ['Laporan kemajuan mingguan '.($jab->nama_tim ?? $jab->nama), 'mingguan', 5, 'Laporan mingguan', '09.30'],
                ],
                default => self::BUTIR_STAF[$jab->nama] ?? [],
            };
            foreach ($butir as $n => [$uraian, $frek, $hari, $output, $tenggat]) {
                ButirTugasRutin::create([
                    'pic_jabatan_id' => $jab->id, 'uraian' => $uraian, 'frekuensi' => $frek, 'hari' => $hari,
                    'output' => $output, 'tenggat' => $tenggat, 'urutan' => $n,
                ]);
            }
        }
    }
}
