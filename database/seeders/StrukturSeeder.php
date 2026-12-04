<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Jabatan;
use App\Models\LokasiKerja;
use App\Models\Pengaturan;
use App\Models\RiwayatJabatan;
use App\Models\Unit;
use App\Models\User;
use Faker\Factory as Faker;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Struktur contoh DPMPTSP Kabupaten Bengkalis: 105 pegawai,
 * 19 pejabat dalam rantai arahan (7 jenjang III + 12 jenjang IV/Ketua Tim).
 * Nama dan NIP adalah data contoh — sesuaikan dengan data kepegawaian.
 */
class StrukturSeeder extends Seeder
{
    public const PASSWORD = 'password';

    /** @var array<string, Unit> */
    public array $unit = [];

    /** @var array<string, Jabatan> */
    public array $jab = [];

    protected int $seq = 0;

    public function run(): void
    {
        foreach (Pengaturan::BAWAAN as $k => [$v, $label, $grup]) {
            Pengaturan::set($k, $v);
        }

        // Koordinat CONTOH di Kota Bengkalis — ganti dengan titik resmi lewat menu Lokasi & Radius
        LokasiKerja::create(['nama' => 'Kantor DPMPTSP', 'lat' => 1.4730000, 'lng' => 102.1170000, 'radius_m' => 120]);
        LokasiKerja::create(['nama' => 'Mal Pelayanan Publik', 'lat' => 1.4700000, 'lng' => 102.1135000, 'radius_m' => 100]);

        $units = [
            'PIM' => ['Pimpinan', 'Pimpinan', 'pimpinan', null],
            'SEK' => ['Sekretariat', 'Sekretariat', 'sekretariat', 'PIM'],
            'SUB_UM' => ['Subbagian Umum & Kepegawaian', 'Subbag Umpeg', 'subbagian', 'SEK'],
            'PEND' => ['Tim Pendukung (Satpam, CS, Pengemudi)', 'Tim Pendukung', 'pendukung', 'SUB_UM'],
            'SUB_PK' => ['Subbagian Perencanaan & Keuangan', 'Subbag PK', 'subbagian', 'SEK'],
            'T_EVA' => ['Tim Evaluasi & Pelaporan', 'Tim Evaluasi', 'tim', 'SEK'],
            'PEL' => ['Bidang Pelayanan Perizinan & MPP', 'Bid. Pelayanan & MPP', 'bidang', 'PIM'],
            'T_BER' => ['Tim Perizinan Berusaha', 'Tim Berusaha', 'tim', 'PEL'],
            'T_NON' => ['Tim Perizinan Non-Berusaha', 'Tim Non-Berusaha', 'tim', 'PEL'],
            'T_FO' => ['Tim Front Office MPP', 'Tim FO MPP', 'tim', 'PEL'],
            'T_KAJ' => ['Tim Kajian Perizinan', 'Tim Kajian', 'tim', 'PEL'],
            'PM' => ['Bidang Penanaman Modal', 'Bid. Penanaman Modal', 'bidang', 'PIM'],
            'T_LKPM' => ['Tim Percepatan LKPM', 'Tim LKPM', 'tim', 'PM'],
            'T_PRO' => ['Tim Promosi Investasi', 'Tim Promosi', 'tim', 'PM'],
            'PNG' => ['Bidang Pengendalian', 'Bid. Pengendalian', 'bidang', 'PIM'],
            'T_AWS' => ['Tim Pengawasan', 'Tim Pengawasan', 'tim', 'PNG'],
            'T_FAS' => ['Tim Fasilitasi', 'Tim Fasilitasi', 'tim', 'PNG'],
            'DAT' => ['Bidang Data & Pengaduan', 'Bid. Data & Pengaduan', 'bidang', 'PIM'],
            'T_ADU' => ['Tim Pengaduan', 'Tim Pengaduan', 'tim', 'DAT'],
            'T_SIS' => ['Tim Data & Sistem', 'Tim Data & Sistem', 'tim', 'DAT'],
        ];
        $i = 0;
        foreach ($units as $k => [$nama, $singkat, $jenis, $parent]) {
            $this->unit[$k] = Unit::create(['nama' => $nama, 'singkatan' => $singkat, 'jenis' => $jenis, 'parent_id' => $parent ? $this->unit[$parent]->id : null, 'urutan' => $i++]);
        }

        // key => [nama, jenjang, eselon, unit, atasan, kode, nama_tim, email]
        $pejabat = [
            'KADIS' => ['Kepala Dinas', 'kadis', 'II.b', 'PIM', null, 'KADIS', null, 'kadis'],
            'SEK' => ['Sekretaris', 'eselon3', 'III.a', 'SEK', 'KADIS', 'SEKRETARIS', null, 'sekretaris'],
            'KB_PEL' => ['Kepala Bidang Pelayanan Perizinan', 'eselon3', 'III.b', 'PEL', 'KADIS', null, null, 'kabid.pelayanan'],
            'KB_PM' => ['Kepala Bidang Penanaman Modal', 'eselon3', 'III.b', 'PM', 'KADIS', null, null, 'kabid.pm'],
            'KB_PNG' => ['Kepala Bidang Pengendalian', 'eselon3', 'III.b', 'PNG', 'KADIS', null, null, 'kabid.pengendalian'],
            'KB_DAT' => ['Kepala Bidang Data & Pengaduan', 'eselon3', 'III.b', 'DAT', 'KADIS', null, null, 'kabid.data'],
            'MD_PM' => ['Penata Kelola Penanaman Modal Ahli Madya', 'jf_madya', null, 'PM', 'KADIS', null, null, 'madya.pm'],
            'MD_PEL' => ['Penata Perizinan Ahli Madya', 'jf_madya', null, 'PEL', 'KADIS', null, 'Tim Kajian Perizinan', 'madya.perizinan'],
            'KS_UM' => ['Kepala Subbagian Umum & Kepegawaian', 'eselon4', 'IV.a', 'SUB_UM', 'SEK', null, null, 'kasubbag.umum'],
            'KS_PK' => ['Kepala Subbagian Perencanaan & Keuangan', 'eselon4', 'IV.a', 'SUB_PK', 'SEK', null, null, 'kasubbag.pk'],
            'KT_EVA' => ['Ketua Tim Evaluasi & Pelaporan', 'jf_muda', null, 'T_EVA', 'SEK', null, 'Tim Evaluasi & Pelaporan', 'ketua.evaluasi'],
            'KT_BER' => ['Ketua Tim Perizinan Berusaha', 'jf_muda', null, 'T_BER', 'KB_PEL', null, 'Tim Perizinan Berusaha', 'ketua.berusaha'],
            'KT_NON' => ['Ketua Tim Perizinan Non-Berusaha', 'jf_muda', null, 'T_NON', 'KB_PEL', null, 'Tim Perizinan Non-Berusaha', 'ketua.nonberusaha'],
            'KT_FO' => ['Koordinator Front Office MPP', 'jf_muda', null, 'T_FO', 'KB_PEL', null, 'Tim Front Office MPP', 'ketua.fo'],
            'KT_LKPM' => ['Ketua Tim LKPM', 'jf_muda', null, 'T_LKPM', 'MD_PM', null, 'Tim Percepatan LKPM', 'ketua.lkpm'],
            'KT_PRO' => ['Ketua Tim Promosi Investasi', 'jf_muda', null, 'T_PRO', 'KB_PM', null, 'Tim Promosi Investasi', 'ketua.promosi'],
            'KT_AWS' => ['Ketua Tim Pengawasan', 'jf_muda', null, 'T_AWS', 'KB_PNG', null, 'Tim Pengawasan', 'ketua.pengawasan'],
            'KT_FAS' => ['Ketua Tim Fasilitasi', 'jf_muda', null, 'T_FAS', 'KB_PNG', null, 'Tim Fasilitasi', 'ketua.fasilitasi'],
            'KT_ADU' => ['Ketua Tim Pengaduan', 'jf_muda', null, 'T_ADU', 'KB_DAT', null, 'Tim Pengaduan', 'ketua.pengaduan'],
            'KT_SIS' => ['Ketua Tim Data & Sistem', 'jf_muda', null, 'T_SIS', 'KB_DAT', null, 'Tim Data & Sistem', 'ketua.sistem'],
        ];

        // [unit, atasan, [[nama jabatan, jumlah, status, jenjang, email demo?]]]
        $staf = [
            ['SUB_UM', 'KS_UM', [['Pelaksana Kepegawaian', 3, 'PNS', 'staf', 'admin'], ['Pelaksana Umum & Rumah Tangga', 3, 'PNS', 'staf', 'staf.umum'], ['Arsiparis Ahli Pertama', 1, 'PNS', 'staf', 'operator.surat']]],
            ['PEND', 'KS_UM', [['Satpam', 4, 'Non-ASN', 'pendukung', 'satpam'], ['Cleaning Service', 4, 'Non-ASN', 'pendukung', 'cs'], ['Pengemudi', 2, 'Non-ASN', 'pendukung']]],
            ['SUB_PK', 'KS_PK', [['Perencana Ahli Pertama', 2, 'PNS'], ['Pengelola Keuangan', 2, 'PNS'], ['Bendahara Pengeluaran', 1, 'PNS'], ['Pelaksana Administrasi Keuangan', 1, 'PPPK']]],
            ['T_EVA', 'KT_EVA', [['Analis Kebijakan Ahli Pertama', 2, 'PNS'], ['Pelaksana Pelaporan', 2, 'PPPK']]],
            ['T_BER', 'KT_BER', [['Analis Perizinan', 1, 'PNS', 'staf', 'staf'], ['Penata Perizinan Ahli Pertama', 2, 'PNS'], ['Pelaksana Verifikasi Berkas', 4, 'PNS'], ['Administrasi Perizinan (Non-ASN)', 2, 'Non-ASN']]],
            ['T_NON', 'KT_NON', [['Penata Perizinan Ahli Pertama', 2, 'PNS'], ['Pelaksana Verifikasi Berkas', 4, 'PNS'], ['Administrasi Perizinan (Non-ASN)', 2, 'Non-ASN']]],
            ['T_FO', 'KT_FO', [['Pelaksana Front Office', 7, 'PNS'], ['Petugas Informasi MPP', 4, 'PPPK']]],
            ['T_KAJ', 'MD_PEL', [['Penata Perizinan Ahli Pertama', 1, 'PNS'], ['Pelaksana Kajian Perizinan', 2, 'PNS']]],
            ['T_LKPM', 'KT_LKPM', [['Penata Kelola PM Ahli Pertama', 2, 'PNS'], ['Pelaksana LKPM', 3, 'PNS']]],
            ['T_PRO', 'KT_PRO', [['Penata Kelola PM Ahli Pertama', 2, 'PNS'], ['Pelaksana Promosi Investasi', 2, 'PPPK']]],
            ['T_AWS', 'KT_AWS', [['Pengawas PM Ahli Pertama', 2, 'PNS'], ['Pelaksana Pengawasan', 4, 'PNS']]],
            ['T_FAS', 'KT_FAS', [['Pelaksana Fasilitasi Usaha', 4, 'PNS']]],
            ['T_ADU', 'KT_ADU', [['Pengelola Pengaduan', 4, 'PNS']]],
            ['T_SIS', 'KT_SIS', [['Pranata Komputer Ahli Pertama', 2, 'PNS'], ['Pengelola Data', 2, 'Non-ASN']]],
        ];

        $faker = Faker::create('id_ID');
        $faker->seed(2026);
        $pass = Hash::make(self::PASSWORD);
        $mulai = now()->subYears(2)->startOfYear();

        $u = 0;
        foreach ($pejabat as $k => [$nama, $jenjang, $eselon, $unit, $atasan, $kode, $tim, $email]) {
            $this->jab[$k] = Jabatan::create([
                'nama' => $nama, 'jenjang' => $jenjang, 'eselon' => $eselon, 'unit_id' => $this->unit[$unit]->id,
                'atasan_id' => $atasan ? $this->jab[$atasan]->id : null, 'kode' => $kode, 'nama_tim' => $tim, 'urutan' => $u++,
            ]);
            $user = $this->buatUser($faker, $pass, $this->jab[$k], 'PNS', $email.'@brief.test');
            RiwayatJabatan::create(['user_id' => $user->id, 'jabatan_id' => $this->jab[$k]->id, 'mulai' => $k === 'KB_PEL' ? now()->subDays(23)->toDateString() : $mulai, 'dasar' => 'SK Bupati Bengkalis No. 800/BKPSDM/'.rand(100, 999)]);
        }

        // Pejabat sebelumnya (contoh mutasi): data jabatan tetap terlihat oleh pejabat baru
        $lama = User::create([
            'name' => $faker->name('male'), 'nip' => $this->nip($faker), 'email' => 'mantan.kabid@brief.test',
            'no_wa' => null, 'status_kepegawaian' => 'PNS', 'role' => Role::Pegawai, // tanpa nomor WA: nomor acak bisa milik orang lain
            'jabatan_id' => null, 'aktif' => false, 'password' => $pass, 'email_verified_at' => now(),
        ]);
        RiwayatJabatan::create(['user_id' => $lama->id, 'jabatan_id' => $this->jab['KB_PEL']->id, 'mulai' => $mulai, 'selesai' => now()->subDays(24)->toDateString(), 'dasar' => 'SK Bupati Bengkalis No. 800/BKPSDM/412']);

        foreach ($staf as [$unit, $atasan, $daftar]) {
            foreach ($daftar as $row) {
                [$nama, $jumlah, $status] = $row;
                $jenjang = $row[3] ?? 'staf';
                $demo = $row[4] ?? null;
                $j = Jabatan::create([
                    'nama' => $nama, 'jenjang' => $jenjang, 'unit_id' => $this->unit[$unit]->id,
                    'atasan_id' => $this->jab[$atasan]->id, 'urutan' => $u++,
                ]);
                $this->jab[$unit.':'.$nama] = $j;
                for ($n = 0; $n < $jumlah; $n++) {
                    $email = ($demo && $n === 0) ? $demo.'@brief.test' : null;
                    $user = $this->buatUser($faker, $pass, $j, $status, $email);
                    if ($demo === 'admin' && $n === 0) {
                        $user->update(['role' => Role::Admin]);
                    }
                    // E-Arsip: Arsiparis = Operator Surat; satu pelaksana umum diberi akses E-Arsip
                    if ($demo === 'operator.surat' && $n === 0) {
                        $user->update(['role' => Role::OperatorSurat]);
                    }
                    if ($demo === 'staf.umum' && $n === 0) {
                        $user->update(['akses_earsip' => true]);
                    }
                    RiwayatJabatan::create(['user_id' => $user->id, 'jabatan_id' => $j->id, 'mulai' => $mulai]);
                }
            }
        }

        User::create([
            'name' => 'Super Admin BRIEF', 'email' => 'superadmin@brief.test', 'role' => Role::SuperAdmin,
            'status_kepegawaian' => 'Non-ASN', 'password' => $pass, 'email_verified_at' => now(),
        ]);
    }

    protected function buatUser($faker, string $pass, Jabatan $jab, string $status, ?string $email = null): User
    {
        $seq = ++$this->seq;

        return User::create([
            'name' => $faker->name(),
            'nip' => $status === 'Non-ASN' ? null : $this->nip($faker, $status),
            'email' => $email ?? sprintf('pegawai%03d@brief.test', $seq),
            'no_wa' => null, // diisi lewat Master Pegawai / Impor Data dengan nomor sebenarnya
            'status_kepegawaian' => $status,
            'role' => Role::Pegawai,
            'jabatan_id' => $jab->id,
            'aktif' => true,
            'password' => $pass,
            'email_verified_at' => now(),
        ]);
    }

    protected function nip($faker, string $status = 'PNS'): string
    {
        $lahir = $faker->dateTimeBetween('-55 years', '-24 years');
        $tmt = $faker->dateTimeBetween('-25 years', '-2 years');

        return $lahir->format('Ymd').$tmt->format('Ym').$faker->randomElement(['1', '2']).$faker->numerify('###');
    }
}
