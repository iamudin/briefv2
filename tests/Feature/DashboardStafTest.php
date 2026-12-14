<?php

use App\Models\Laporan;
use App\Models\Tugas;
use App\Models\User;
use App\Support\Akses;
use App\Support\Menu;
use Carbon\CarbonInterface;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

/**
 * Dashboard staf: statistik tugas (semua / tuntas / sebagian / ada kendala) dari hasil
 * laporan terakhir, dan riwayat tugas per minggu. Untuk staf & tim pendukung.
 */
test('dashboard staf menampilkan statistik tugas dan riwayat per minggu', function () {
    $this->seed(DatabaseSeeder::class);
    $masuk = function (string $email): User {
        Akses::reset();
        session()->forget('jabatan_aktif');
        $u = User::where('email', $email)->firstOrFail();
        test()->actingAs($u);

        return $u;
    };

    // Akses: staf & tim pendukung boleh; pejabat tidak
    $staf = $masuk('staf@brief.test');
    expect(collect(Menu::grup())->pluck('items')->flatten(1)->pluck('route'))->toContain('staf.dashboard')
        ->and(collect(Menu::mobile())->pluck('route'))->toContain('staf.dashboard');
    foreach (['/dashboard-saya', '/dashboard-saya?periode=minggu', '/dashboard-saya?periode=3bulan'] as $url) {
        $this->get($url)->assertOk();
    }
    $masuk('satpam@brief.test');
    $this->get('/dashboard-saya')->assertOk();
    foreach (['ketua.berusaha@brief.test', 'kadis@brief.test'] as $email) {
        $masuk($email);
        $this->get('/dashboard-saya')->assertForbidden();
    }

    // Statistik sama dengan data: tugas aktif milik staf pada bulan ini, dikelompokkan hasil laporan terakhir
    $masuk('staf@brief.test');
    $tugas = Tugas::where('pic_user_id', $staf->id)->aktif()
        ->whereBetween('tanggal', [today()->startOfMonth()->toDateString(), today()->toDateString()])->with('laporanTerakhir')->get();
    $hasil = $tugas->countBy(fn ($t) => $t->laporanTerakhir?->status_hasil ?? 'belum');
    expect($tugas)->not->toBeEmpty();

    $c = Livewire::test('pages::brief.dashboard-saya')->assertSee('Riwayat tugas per minggu');
    expect($c->instance()->hitung($c->instance()->tugas))->toBe([
        'semua' => $tugas->count(),
        'tuntas' => $hasil['tuntas'] ?? 0,
        'sebagian' => $hasil['sebagian'] ?? 0,
        'kendala' => $hasil['kendala'] ?? 0,
        'belum' => $hasil['belum'] ?? 0,
    ]);

    // Riwayat per minggu: kunci = Senin tiap minggu, hanya tugas milik staf ini
    $mingguan = $c->instance()->mingguan;
    expect($mingguan->keys()->every(fn ($k) => Date::parse($k)->dayOfWeek === CarbonInterface::MONDAY))->toBeTrue()
        ->and($mingguan->flatten(1)->pluck('pic_user_id')->unique()->all())->toBe([$staf->id]);
    $c->assertSee('Minggu ke-'.today()->isoWeek())
        ->assertSeeHtml('data-filter="'.($hasil->keys()->first()).'"'); // badge minggu = tombol filter

    // 3 bulan mencakup lebih banyak minggu; label hasil tampil
    $c->set('periode', '3bulan');
    expect($c->instance()->mingguan->count())->toBeGreaterThan($mingguan->count());
    if (Laporan::where('user_id', $staf->id)->where('status_hasil', 'kendala')->exists()) {
        $c->assertSee('Ada kendala');
    }
});
