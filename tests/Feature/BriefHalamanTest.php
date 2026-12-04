<?php

use App\Models\SetupJabatan;
use App\Models\Tugas;
use App\Models\User;
use App\Support\Akses;
use Database\Seeders\DatabaseSeeder;

/**
 * Uji asap: setiap halaman dapat dibuka oleh peran yang berhak,
 * dan ditolak (403) untuk peran yang tidak berhak.
 * Satu test agar data contoh cukup di-seed sekali.
 */
test('setiap halaman BRIEF dapat dibuka sesuai peran', function () {
    $this->seed(DatabaseSeeder::class);

    $boleh = [
        'staf@brief.test' => ['/hari-ini', '/tupoksi', '/lapor', '/pesan', '/jadwal', '/bebas-tugas'],
        'satpam@brief.test' => ['/checklist', '/pesan', '/jadwal', '/bebas-tugas'],
        'kadis@brief.test' => ['/bebas-tugas', '/tim/verifikasi', '/arahan/kadis', '/dashboard', '/dashboard?tab=mingguan', '/dashboard?tab=bulanan', '/kepatuhan', '/pegawai', '/peta', '/pembinaan', '/setup/progres'],
        'kabid.pelayanan@brief.test' => ['/tim/bagi-tugas', '/tim/verifikasi', '/bebas-tugas', '/setup', '/dashboard', '/pegawai', '/hari-ini', '/setup/progres'],
        'ketua.berusaha@brief.test' => ['/tim/dashboard', '/tim/dashboard?tab=mingguan', '/tim/dashboard?tab=bulanan', '/tim/bagi-tugas', '/tim/verifikasi', '/setup', '/hari-ini', '/pegawai'],
        'kasubbag.umum@brief.test' => ['/tim/dashboard'],
        'kabid.data@brief.test' => ['/setup'],
        'ketua.sistem@brief.test' => ['/setup'],
        'madya.perizinan@brief.test' => ['/tim/bagi-tugas', '/tim/verifikasi'],
        'admin@brief.test' => ['/admin/pegawai', '/admin/jabatan', '/admin/unit', '/admin/lokasi', '/admin/pengaturan', '/admin/checklist', '/admin/impor', '/setup/progres', '/hari-ini'],
        'superadmin@brief.test' => ['/admin/pegawai', '/admin/jabatan', '/admin/audit', '/admin/proses', '/dashboard', '/kepatuhan', '/peta'],
    ];
    $tolak = [
        'staf@brief.test' => ['/dashboard', '/tim/dashboard', '/arahan/kadis', '/admin/pegawai', '/admin/impor', '/tim/bagi-tugas', '/kepatuhan'],
        'ketua.berusaha@brief.test' => ['/arahan/kadis', '/admin/pegawai', '/kepatuhan', '/dashboard'],
        'kabid.pelayanan@brief.test' => ['/tim/dashboard'],
        'kadis@brief.test' => ['/tim/dashboard'],
        'admin@brief.test' => ['/admin/audit', '/admin/proses'],
    ];

    $gagal = [];
    foreach ($boleh as $email => $urls) {
        $u = User::where('email', $email)->firstOrFail();
        foreach ($urls as $url) {
            Akses::reset();
            $res = $this->actingAs($u)->get($url);
            if ($res->status() !== 200) {
                $gagal[] = "$email $url => ".$res->status().' '.($res->exception?->getMessage() ?? '');
            }
        }
    }
    foreach ($tolak as $email => $urls) {
        $u = User::where('email', $email)->firstOrFail();
        foreach ($urls as $url) {
            Akses::reset();
            $res = $this->actingAs($u)->get($url);
            if ($res->status() !== 403) {
                $gagal[] = "$email $url seharusnya 403, dapat ".$res->status();
            }
        }
    }
    // Profil pegawai & tinjau setup
    $kadis = User::where('email', 'kadis@brief.test')->first();
    $staf = User::where('email', 'staf@brief.test')->first();
    Akses::reset();
    $r = $this->actingAs($kadis)->get('/pegawai/'.$staf->id);
    if ($r->status() !== 200) {
        $gagal[] = 'profil pegawai => '.$r->status().' '.($r->exception?->getMessage() ?? '');
    }
    $setup = SetupJabatan::where('status', 'diajukan')->first();
    Akses::reset();
    $r = $this->actingAs($kadis)->get('/setup/'.$setup->id.'/tinjau');
    if ($r->status() !== 200) {
        $gagal[] = 'tinjau setup => '.$r->status().' '.($r->exception?->getMessage() ?? '');
    }
    $tugas = Tugas::where('pic_user_id', $staf->id)->where('tanggal', today()->toDateString())->whereNull('status_inisiatif')->first();
    if ($tugas) {
        Akses::reset();
        $r = $this->actingAs($staf)->get('/lapor/'.$tugas->id);
        if ($r->status() !== 200) {
            $gagal[] = 'lapor tugas => '.$r->status().' '.($r->exception?->getMessage() ?? '');
        }
    }

    expect($gagal)->toBe([]);
})->skip(fn () => today()->isWeekend(), 'Data hari ini hanya dibuat pada hari kerja.');

test('dashboard tim eselon IV hanya memuat anggota timnya', function () {
    $this->seed(DatabaseSeeder::class);
    $ketua = User::where('email', 'ketua.berusaha@brief.test')->first();
    $anggota = $ketua->jabatan->stafLangsung();
    $lain = User::where('email', 'kasubbag.umum@brief.test')->first()->jabatan->stafLangsung()->first();
    expect($anggota)->not->toBeEmpty();

    Akses::reset();
    $this->actingAs($ketua);
    $c = Livewire\Livewire::test('pages::brief.dashboard-tim')
        ->assertSee('Kewajiban jabatan hari ini')->assertSee('Anggota tim hari ini')
        ->assertSee($anggota->first()->name)->assertDontSee($lain->name);
    expect($c->instance()->anggota->pluck('id')->sort()->values()->all())->toBe($anggota->pluck('id')->sort()->values()->all());

    $c->set('tab', 'bulanan')->assertSee('Rekap anggota')->assertSee($anggota->first()->name)
        ->call('ekspor')->assertFileDownloaded();
})->skip(fn () => today()->isWeekend(), 'Data hari ini hanya dibuat pada hari kerja.');
