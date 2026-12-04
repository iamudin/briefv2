<?php

use App\Models\Arahan;
use App\Models\ButirTugasRutin;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\PesanLangsung;
use App\Models\SetupJabatan;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\User;
use App\Services\TugasService;
use App\Support\Akses;
use Database\Seeders\DatabaseSeeder;
use Livewire\Livewire;

function sebagai(string $email): User
{
    Akses::reset();
    session()->forget('jabatan_aktif');
    $u = User::where('email', $email)->firstOrFail();
    test()->actingAs($u);

    return $u;
}

test('alur arahan berjenjang sampai verifikasi, mutasi pejabat, dan Plh', function () {
    $this->seed(DatabaseSeeder::class);
    $hari = today()->toDateString();
    $kbPel = Jabatan::where('nama', 'Kepala Bidang Pelayanan Perizinan')->first();
    $ktBer = Jabatan::where('nama', 'Ketua Tim Perizinan Berusaha')->first();

    // 1. Kadis memperbarui arahan + menambah instruksi prioritas ke Kabid Data (belum mengirim arahan)
    sebagai('kadis@brief.test');
    $kbDat = Jabatan::where('nama', 'Kepala Bidang Data & Pengaduan')->first();
    Livewire::test('pages::brief.arahan-kadis')
        ->set('umum', 'Fokus hari ini: tuntaskan pengaduan yang lewat 3 hari.')
        ->call('tambah')
        ->set('instruksi.2.isi', 'Selesaikan 5 pengaduan tertunda hari ini.')
        ->set('instruksi.2.tujuan_jabatan_id', $kbDat->id)
        ->set('instruksi.2.tenggat', '14.00')
        ->call('kirim')->assertHasNoErrors();
    $ins = InstruksiPrioritas::where('tujuan_jabatan_id', $kbDat->id)->latest('id')->first();
    expect($ins)->not->toBeNull();

    // 2. Kabid Data (Eselon III) menanggapi dan menuntaskan instruksi di Bagi Tugas, lalu membagikan
    //    arahan + tugas khusus ke Ketua Tim (jabatan pejabat bawahan, kunci "j{id}")
    sebagai('kabid.data@brief.test');
    $ktAdu = Jabatan::where('nama', 'Ketua Tim Pengaduan')->first();
    Livewire::test('pages::brief.bagi-tugas')
        ->assertSee('SIAP, tindak lanjuti')
        ->call('tanggapi', $ins->id)
        ->set('arahanTim', 'Tim Pengaduan selesaikan pengaduan tertunda sebelum 13.00.')
        ->set('baris.0.judul', 'Tuntaskan 5 pengaduan tertunda')
        ->set('baris.0.pic', 'j'.$ktAdu->id)
        ->set('baris.0.tenggat', '13.00')
        ->call('bagikan')->assertHasNoErrors();
    // Instruksi = tugas dari Kadis: Kabid melaporkan sendiri lewat Lapor Tugas, Kadis memverifikasi
    $tIns = Tugas::where('instruksi_id', $ins->id)->whereNull('induk_id')->firstOrFail();
    expect($tIns->pic_jabatan_id)->toBe($kbDat->id)->and($tIns->sumber)->toBe('prioritas');
    Livewire::test('pages::brief.lapor', ['tugas' => $tIns])
        ->set('hasil', '5 pengaduan selesai ditindaklanjuti.')->set('statusHasil', 'tuntas')
        ->call('kirim')->assertHasNoErrors();
    $lapIns = Laporan::where('tugas_id', $tIns->id)->firstOrFail();
    expect($lapIns->verifikasi)->toBe('menunggu')->and($ins->fresh()->status)->toBe('ditanggapi');
    sebagai('kadis@brief.test');
    Livewire::test('pages::brief.verifikasi')->assertSee('5 pengaduan selesai ditindaklanjuti.')->call('putuskan', $lapIns->id, 'diterima');
    expect($ins->fresh()->status)->toBe('tuntas')->and($tIns->fresh()->status)->toBe('tuntas');
    sebagai('kabid.data@brief.test');
    $arahanDat = Arahan::where('tanggal', $hari)->where('pengirim_jabatan_id', $kbDat->id)->first();
    expect($arahanDat)->not->toBeNull()
        ->and(Tugas::where('tanggal', $hari)->where('pic_jabatan_id', $ktAdu->id)->whereNull('pic_user_id')->where('judul', 'Tuntaskan 5 pengaduan tertunda')->exists())->toBeTrue();

    // 3. Ketua Tim Berusaha: turunkan tugas prioritas dari Kabid ke staf, bagikan tugas khusus
    $ketua = sebagai('ketua.berusaha@brief.test');
    $staf = User::where('email', 'staf@brief.test')->first();
    $masuk = Tugas::where('tanggal', $hari)->where('pic_jabatan_id', $ktBer->id)->whereNull('pic_user_id')->where('sumber', 'prioritas')->first();
    Livewire::test('pages::brief.bagi-tugas')
        ->set("alihKe.{$masuk->id}", 'u'.$staf->id)
        ->call('alihkan', $masuk->id)
        ->set('arahanTim', 'Prioritaskan berkas lewat SLA, lapor dengan bukti.')
        ->set('baris.0.judul', 'Telepon pemohon berkas tidak lengkap')
        ->set('baris.0.pic', 'u'.$staf->id)
        ->set('baris.0.tenggat', '13.00')
        ->call('bagikan')->assertHasNoErrors();
    expect($masuk->fresh()->status)->toBe('dialihkan');
    $tugasStaf = Tugas::where('tanggal', $hari)->where('pic_user_id', $staf->id)->where('judul', 'Telepon pemohon berkas tidak lengkap')->firstOrFail();

    // 4. Staf SIAP (dengan koordinat di dalam radius kantor) dan melapor
    sebagai('staf@brief.test');
    Livewire::test('pages::brief.hari-ini')->call('konfirmasiSiap', 1.4731, 102.1171, 10);
    $siap = Siap::where('user_id', $staf->id)->where('tanggal', $hari)->first();
    expect($siap->dalam_radius)->toBeTrue();
    Livewire::test('pages::brief.lapor', ['tugas' => $tugasStaf])
        ->set('hasil', '6 pemohon dihubungi, 4 melengkapi berkas.')
        ->set('statusHasil', 'tuntas')
        ->call('kirim', 1.4731, 102.1171, 12)->assertHasNoErrors();
    $laporan = Laporan::where('tugas_id', $tugasStaf->id)->firstOrFail();
    expect($tugasStaf->fresh()->status)->toBe('dilaporkan');

    // 4b. Tupoksi: pilih → batalkan → pilih lagi harus kembali "Dipilih"
    $butirKondisional = ButirTugasRutin::where('pic_jabatan_id', $staf->jabatan_id)->where('frekuensi', 'kondisional')->first();
    $tup = Livewire::test('pages::brief.tupoksi')->call('pilih', $butirKondisional->id);
    $aktif = fn () => Tugas::where('pic_user_id', $staf->id)->where('tanggal', $hari)->where('butir_rutin_id', $butirKondisional->id)->where('status', '!=', 'batal')->count();
    expect($aktif())->toBe(1);
    $tup->call('pilih', $butirKondisional->id);
    expect($aktif())->toBe(0);
    $tup->call('pilih', $butirKondisional->id)->assertSee('Dipilih');
    expect($aktif())->toBe(1)
        ->and(Tugas::where('pic_user_id', $staf->id)->where('tanggal', $hari)->where('butir_rutin_id', $butirKondisional->id)->count())->toBe(1);

    // 5. Ketua Tim memverifikasi dan menyetujui inisiatif
    sebagai('ketua.berusaha@brief.test');
    $inisiatif = Tugas::where('pic_user_id', $staf->id)->where('status_inisiatif', 'menunggu')->first();
    Livewire::test('pages::brief.verifikasi')
        ->call('putuskan', $laporan->id, 'dikembalikan')->assertHasErrors()   // wajib catatan
        ->call('putuskan', $laporan->id, 'diterima')
        ->call('inisiatifPutus', $inisiatif->id, true);
    expect($tugasStaf->fresh()->status)->toBe('tuntas')
        ->and($laporan->fresh()->verifikator_jabatan_id)->toBe($ktBer->id)
        ->and($inisiatif->fresh()->status_inisiatif)->toBe('disetujui');

    // 6. Kadis menegur Kabid Pelayanan (melekat pada jabatan)
    sebagai('kadis@brief.test');
    PesanLangsung::create(['jenis' => 'teguran', 'pengirim_jabatan_id' => Jabatan::where('kode', 'KADIS')->value('id'), 'penerima_jabatan_id' => $kbPel->id, 'isi' => 'Uji teguran jabatan.']);

    // 7. Mutasi: Admin menempatkan pegawai lain sebagai Kabid Pelayanan
    sebagai('superadmin@brief.test');
    $lama = $kbPel->pemegang();
    $baru = User::where('email', 'pegawai090@brief.test')->first() ?? User::whereHas('jabatan', fn ($q) => $q->where('jenjang', 'staf'))->first();
    Livewire::test('pages::admin.pegawai')
        ->call('ubah', $baru->id)
        ->set('form.jabatan_id', $kbPel->id)
        ->set('form.dasar', 'SK Bupati No. 821/UJI')
        ->call('simpan')->assertHasNoErrors();
    expect($baru->fresh()->jabatan_id)->toBe($kbPel->id)
        ->and($lama->fresh()->jabatan_id)->toBeNull();

    // Pejabat baru melihat riwayat arahan, setup, dan teguran jabatan pendahulunya
    sebagai($baru->email);
    expect(Akses::jabatan()->id)->toBe($kbPel->id);
    $riwayat = Arahan::where('pengirim_jabatan_id', $kbPel->id)->where('tanggal', '<', $hari)->count();
    expect($riwayat)->toBeGreaterThan(10)
        ->and(PesanLangsung::masuk()->where('isi', 'Uji teguran jabatan.')->exists())->toBeTrue()
        ->and($kbPel->setupAktif)->not->toBeNull();
    $this->get('/tim/bagi-tugas')->assertOk()->assertSee('Riwayat arahan');
    $this->get('/arahan/bidang')->assertRedirect('/tim/bagi-tugas');

    // 8. Plh: Sekretaris berhalangan, Kasubbag Umum menjadi Plh
    $sek = Jabatan::where('kode', 'SEKRETARIS')->first();
    $kasubbag = User::where('email', 'kasubbag.umum@brief.test')->first();
    $sek->update(['plh_user_id' => $kasubbag->id, 'plh_mulai' => today()->subDay(), 'plh_sampai' => today()->addDays(3)]);
    sebagai('kasubbag.umum@brief.test');
    expect(array_keys(Akses::jabatanTersedia()))->toContain($sek->id);
    $this->post('/ganti-jabatan', ['jabatan_id' => $sek->id])->assertRedirect('/beranda');
    Akses::reset();
    expect(Akses::jabatan()->id)->toBe($sek->id)->and(Akses::sebagaiPlh())->toBeTrue();
    $this->get('/tim/bagi-tugas')->assertOk();
    $this->get('/tim/verifikasi')->assertOk();

    // 9. Setup: Ketua Tim Data & Sistem (belum mulai) mengisi F1–F6, Kabid Data menyetujui
    sebagai('ketua.sistem@brief.test');
    $ktSis = Jabatan::where('nama', 'Ketua Tim Data & Sistem')->first();
    $picStaf = $ktSis->bawahan()->first()->id;
    $c = Livewire::test('pages::brief.setup')
        ->set('dasar', 'SK Penempatan No. 1/2026')->call('lanjut')
        ->call('lanjut')
        ->set('fungsi', 'Mengelola data dan sistem informasi perizinan.')
        ->set('butir', [
            ['uraian' => 'Pemeliharaan server', 'frekuensi' => 'harian', 'hari' => null, 'output' => 'Log', 'pic' => $picStaf, 'tenggat' => '14.30', 'rhk' => '1'],
            ['uraian' => 'Cadangan data', 'frekuensi' => 'mingguan', 'hari' => 5, 'output' => 'Berkas cadangan', 'pic' => $picStaf, 'tenggat' => '14.30', 'rhk' => '1'],
            ['uraian' => 'Validasi data', 'frekuensi' => 'harian', 'hari' => null, 'output' => 'Data valid', 'pic' => $picStaf, 'tenggat' => '14.00', 'rhk' => '1'],
        ])->call('lanjut')
        ->set('rhk', [['atasan' => 'Tertanganinya pengaduan', 'saya' => 'Tersedianya sistem andal', 'indikator' => 'Uptime', 'target' => '99%']])->call('lanjut')
        ->call('lanjut')
        ->call('lanjut')->assertHasNoErrors();
    $setup = SetupJabatan::where('jabatan_id', $ktSis->id)->first();
    expect($setup->status)->toBe('diajukan')->and($setup->butir()->count())->toBe(3);

    sebagai('kabid.data@brief.test');
    Livewire::test('pages::brief.setup-tinjau', ['setup' => $setup])->call('setujui');
    expect($setup->fresh()->status)->toBe('disetujui');

    // Tugas rutin staf Tim Data & Sistem kini dapat terbit
    $n = app(TugasService::class)->terbitkanRutin(today()->isWeekend() ? today()->next('Monday') : today());
    expect($n)->toBeGreaterThan(0);
})->skip(fn () => today()->isWeekend(), 'Data hari ini hanya dibuat pada hari kerja.');
