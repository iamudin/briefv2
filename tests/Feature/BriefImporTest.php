<?php

use App\Models\Arahan;
use App\Models\Jabatan;
use App\Models\RiwayatJabatan;
use App\Models\User;
use App\Services\ImporService;
use App\Support\Akses;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ProduksiSeeder;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Tulis berkas XLSX uji dengan sheet Struktur & Pegawai. */
function berkasImpor(array $struktur, array $pegawai): string
{
    $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
    $w = new Writer;
    $w->openToFile($path);
    $w->getCurrentSheet()->setName('Struktur');
    $w->addRow(Row::fromValues(['Kode jabatan*', 'Nama jabatan*', 'Jenjang*', 'Eselon', 'Kode atasan*', 'Unit*', 'Unit induk', 'Jenis unit', 'Nama tim', 'Aktif']));
    foreach ($struktur as $r) {
        $w->addRow(Row::fromValues($r));
    }
    $w->addNewSheetAndMakeItCurrent()->setName('Pegawai');
    $w->addRow(Row::fromValues(['Nama*', 'NIP', 'Email*', 'No. WA', 'Status', 'Kode jabatan', 'TMT jabatan', 'Dasar SK', 'Peran sistem', 'Aktif']));
    foreach ($pegawai as $r) {
        $w->addRow(Row::fromValues($r));
    }
    $w->close();

    return $path;
}

$strukturValid = [
    ['KADIS', 'Kepala Dinas', 'Kepala Dinas', 'II.b', '', 'Pimpinan', '', 'pimpinan', '', 'ya'],
    ['SEKRETARIS', 'Sekretaris', 'Eselon III', 'III.a', 'KADIS', 'Sekretariat', 'Pimpinan', '', '', 'ya'],
    ['KB_PEL', 'Kepala Bidang Pelayanan Perizinan', 'eselon3', 'III.b', 'KADIS', 'Bidang Pelayanan Perizinan & MPP', 'Pimpinan', '', '', 'ya'],
    ['KT_BER', 'Ketua Tim Perizinan Berusaha', 'Ketua Tim', '', 'KB_PEL', 'Tim Perizinan Berusaha', 'Bidang Pelayanan Perizinan & MPP', '', 'Tim Perizinan Berusaha', 'ya'],
    ['BER_VER', 'Pelaksana Verifikasi Berkas', 'Pelaksana', '', 'KT_BER', 'Tim Perizinan Berusaha', 'Bidang Pelayanan Perizinan & MPP', '', '', 'ya'],
];
$pegawaiValid = [
    ['Drs. Kepala Dinas', '197001011995031001', 'kadis@bengkaliskab.go.id', '081200000001', 'PNS', 'KADIS', '2025-01-02', 'SK 1', 'pegawai', 'ya'],
    ['Sekretaris, S.H.', '197502022000032002', 'sekretaris@bengkaliskab.go.id', '', 'PNS', 'SEKRETARIS', '02/01/2025', '', '', ''],
    ['Kabid Pelayanan', '198003032005011003', 'kabid@bengkaliskab.go.id', '', 'PNS', 'KB_PEL', '', '', '', ''],
    ['Ketua Tim', '198504042010012004', 'ketua@bengkaliskab.go.id', '', 'PNS', 'KT_BER', '', '', '', ''],
    ['Staf Satu', '199005052015011005', 'staf1@bengkaliskab.go.id', '', 'PPPK', 'BER_VER', '', '', '', ''],
    ['Staf Dua', '', 'staf2@bengkaliskab.go.id', '', 'Honorer', 'BER_VER', '', '', '', ''],
];

test('impor struktur dan pegawai dari database kosong', function () use ($strukturValid, $pegawaiValid) {
    $this->seed(ProduksiSeeder::class);
    $svc = app(ImporService::class);
    $data = $svc->baca(berkasImpor($strukturValid, $pegawaiValid), 'xlsx');
    $h = $svc->periksa($data);

    expect($h['galat'])->toBe(0)
        ->and($h['ringkas'])->toMatchArray(['jabatan_baru' => 5, 'pegawai_baru' => 6]);

    $hasil = $svc->terapkan($h, ['kata_sandi' => 'rahasia123']);
    expect($hasil['jabatan_baru'])->toBe(5)->and($hasil['pegawai_baru'])->toBe(6)->and($hasil['mutasi'])->toBe(6);

    $ver = Jabatan::where('kode', 'BER_VER')->first();
    expect($ver->atasan->kode)->toBe('KT_BER')
        ->and($ver->atasan->atasan->kode)->toBe('KB_PEL')
        ->and($ver->jenjang->value)->toBe('staf')
        ->and($ver->pegawai()->count())->toBe(2)
        ->and($ver->unit->parent->nama)->toBe('Bidang Pelayanan Perizinan & MPP')
        ->and(Jabatan::where('kode', 'KT_BER')->first()->jenjang->value)->toBe('jf_muda');

    $staf2 = User::where('email', 'staf2@bengkaliskab.go.id')->first();
    expect($staf2->status_kepegawaian)->toBe('Non-ASN')
        ->and(Hash::check('rahasia123', $staf2->password))->toBeTrue()
        ->and(RiwayatJabatan::where('user_id', User::where('email', 'sekretaris@bengkaliskab.go.id')->value('id'))->value('mulai')->toDateString())->toBe('2025-01-02');

    // Impor ulang berkas yang sama: tidak ada duplikat maupun mutasi
    $h2 = $svc->periksa($svc->baca(berkasImpor($strukturValid, $pegawaiValid), 'xlsx'));
    expect($h2['ringkas'])->toMatchArray(['jabatan_baru' => 0, 'pegawai_baru' => 0]);
    expect($svc->terapkan($h2)['mutasi'])->toBe(0);
    expect(User::count())->toBe(7);
});

test('galat impor terdeteksi per baris', function () use ($strukturValid) {
    $this->seed(ProduksiSeeder::class);
    $svc = app(ImporService::class);
    $struktur = array_merge($strukturValid, [
        ['KB_PEL', 'Ganda', 'eselon3', '', 'KADIS', 'Sekretariat', '', '', '', ''],          // kode ganda
        ['X_A', 'Jabatan A', 'staf', '', 'X_B', 'Tim X', '', '', '', ''],                      // siklus A↔B
        ['X_B', 'Jabatan B', 'staf', '', 'X_A', 'Tim X', '', '', '', ''],
        ['X_C', 'Jabatan C', 'entah', '', 'TIDAK_ADA', 'Tim X', 'Unit Hantu', '', '', ''],     // jenjang, atasan, induk
    ]);
    $pegawai = [
        ['Satu', 198805202012112848.0, 'satu@x.go.id', '', 'PNS', 'BER_VER', '', '', '', ''],  // NIP sebagai angka
        ['Dua', '1988', 'bukan-email', '', 'PNS', 'BER_VER', '', '', '', ''],
        ['Tiga', '', 'tiga@x.go.id', '', 'PNS', 'KB_PEL', '', '', '', ''],
        ['Empat', '', 'empat@x.go.id', '', 'PNS', 'KB_PEL', '', '', '', ''],                    // pejabat ganda
        ['Lima', '', 'lima@x.go.id', '', 'PNS', 'ZZZ', 'kemarin', '', 'raja', ''],
    ];
    $h = $svc->periksa($svc->baca(berkasImpor($struktur, $pegawai), 'xlsx'));
    $semua = collect($h['struktur'])->pluck('galat')->flatten()->merge(collect($h['pegawai'])->pluck('galat')->flatten())->implode(' | ');

    expect($h['galat'])->toBeGreaterThan(8);
    foreach (['ganda', 'siklus', 'tidak dikenali', 'tidak ada di berkas', 'Unit induk', 'sebagai angka', '18 digit', 'Email tidak valid', 'hanya satu pemegang', 'ZZZ tidak ditemukan', 'TMT', 'Peran'] as $kata) {
        expect($semua)->toContain($kata);
    }
    expect(fn () => $svc->terapkan($h))->toThrow(HttpException::class);
    expect(Jabatan::count())->toBe(0);
});

test('ekspor data saat ini lalu impor ulang konsisten, dan mutasi lewat berkas', function () {
    $this->seed(DatabaseSeeder::class);
    $svc = app(ImporService::class);
    $path = tempnam(sys_get_temp_dir(), 'eks').'.xlsx';
    $svc->tulisTemplat($path, true);

    $h = $svc->periksa($svc->baca($path, 'xlsx'), true);
    expect($h['galat'])->toBe(0)
        ->and($h['ringkas']['jabatan_baru'])->toBe(0)
        ->and($h['ringkas']['pegawai_baru'])->toBe(0)
        ->and($h['ringkas']['pegawai_ubah'])->toBe(User::count());
    expect($svc->terapkan($h, ['oleh' => 1])['mutasi'])->toBe(0);

    // Mutasi: ganti Kabid Pelayanan lewat berkas
    $kb = Jabatan::where('nama', 'Kepala Bidang Pelayanan Perizinan')->first();
    $lama = $kb->pemegang();
    $calon = User::where('email', 'pegawai090@brief.test')->first();
    $data = $svc->baca($path, 'xlsx');
    $kodeKb = $kb->kode ?? 'ID-'.$kb->id;
    foreach ($data['pegawai'] as &$r) {
        if ($r['email'] === $lama->email) {
            $r['kode_jabatan'] = '';
        }
        if ($r['email'] === $calon->email) {
            $r['kode_jabatan'] = $kodeKb;
            $r['tmt_jabatan'] = today()->toDateString();
            $r['dasar_sk'] = 'SK Mutasi 2026';
        }
    }
    unset($r);
    $h = $svc->periksa($data, true);
    expect($h['galat'])->toBe(0);
    $svc->terapkan($h);

    expect($calon->fresh()->jabatan_id)->toBe($kb->id)
        ->and($lama->fresh()->jabatan_id)->toBeNull()
        ->and(Arahan::where('pengirim_jabatan_id', $kb->id)->count())->toBeGreaterThan(10)
        ->and(RiwayatJabatan::where('user_id', $calon->id)->where('jabatan_id', $kb->id)->value('dasar'))->toBe('SK Mutasi 2026');

    // Halaman impor dapat dibuka & memeriksa berkas lewat Livewire
    $this->actingAs(User::where('email', 'admin@brief.test')->first());
    Akses::reset();
    $file = UploadedFile::fake()->createWithContent('data.xlsx', file_get_contents($path));
    Livewire::test('pages::admin.impor')->set('berkas', $file)->assertSet('pratinjau.galat', 0)->assertSee('Pegawai diperbarui');
})->skip(fn () => today()->isWeekend(), 'Data hari ini hanya dibuat pada hari kerja.');
