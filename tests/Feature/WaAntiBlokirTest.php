<?php

use App\Enums\Role;
use App\Jobs\KirimWhatsApp;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\OtpWhatsAppService;
use App\Services\WhatsAppService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;

/**
 * Pengaman anti-blokir WhatsApp: pesan personal (nama, jabatan, tanggal), jadwal kirim berjeda,
 * lewati duplikat, kedaluwarsa, dan rem darurat. Gateway dipalsukan (Http::fake).
 */
beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->gagal = false;
    Http::fake(['wa.test/*' => fn () => $this->gagal
        ? Http::response(['message' => 'Session not connected'], 500)
        : Http::response(['data' => ['key' => ['id' => 'WAID']]])]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    WhatsAppService::simpanApiKey('wag_uji');
    Pengaturan::set('wa.aktif', '1');
    $this->travelTo(now()->setDate(2026, 12, 17)->setTime(7, 45));
});

function pegawaiWa(): User
{
    $u = User::whereNotNull('jabatan_id')->where('aktif', true)->first();
    $u->update(['no_wa' => '081234567801']);

    return $u->fresh('jabatan');
}

test('notifikasi WhatsApp menyapa nama, jabatan, dan tanggal', function () {
    $u = pegawaiWa();
    Notifikasi::create(['user_id' => $u->id, 'jenis' => 'pengingat_siap', 'judul' => 'Segera tekan SIAP', 'isi' => 'Batas SIAP pukul 08.00.']);

    $teks = WhatsappPesan::where('user_id', $u->id)->where('jenis', 'pengingat_siap')->sole()->teks;
    expect($teks)->toContain($u->name)->toContain($u->jabatan->nama)->toContain('Kamis')->toContain('17 Desember 2026')
        ->toContain('Segera tekan SIAP')->toContain('Batas SIAP pukul 08.00.');

    // Ke jabatan: Plh disapa sebagai "Plh. {jabatan}"
    $jab = Jabatan::whereHas('pegawai')->where('id', '!=', $u->jabatan_id)->first();
    $jab->update(['plh_user_id' => $u->id, 'plh_mulai' => today()->subDay(), 'plh_sampai' => today()->addDay()]);
    Notifikasi::create(['jabatan_id' => $jab->id, 'jenis' => 'tugas', 'judul' => 'Tugas baru', 'isi' => 'Rekap berkas.']);
    expect(WhatsappPesan::where('user_id', $u->id)->where('jenis', 'tugas')->sole()->teks)->toContain('Plh. '.$jab->nama);

    // Teks tanpa penerima (dipakai verifikasi nomor baru) tidak berubah
    expect(WhatsAppService::teks('Kode masuk', 'Kode: 123456'))->toStartWith('*BRIEF — DPMPTSP Kab.')->not->toContain('Yth.');
});

test('pesan massal dijadwalkan berjeda acak, tidak sekaligus', function () {
    Pengaturan::set('wa.jeda_min', '8');
    Pengaturan::set('wa.jeda_maks', '20');
    $wa = app(WhatsAppService::class);
    $u = pegawaiWa();

    $jadwal = collect(range(1, 6))->map(fn ($i) => $wa->antrekan('6281234567'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), "Pesan $i", 'pengingat', $u->id)->jadwal_at->timestamp);
    $jarak = $jadwal->sliding(2)->map(fn ($p) => $p->last() - $p->first());

    expect($jadwal->first())->toBe(now()->timestamp)
        ->and($jarak->min())->toBeGreaterThanOrEqual(8)
        ->and($jarak->max())->toBeLessThanOrEqual(20);

    // Pesan uji admin tidak ikut antre jeda
    expect($wa->antrekan('6281234567999', 'uji', 'uji')->jadwal_at->timestamp)->toBe(now()->timestamp);
});

test('notifikasi sama ke orang yang sama dalam 10 menit dilewati', function () {
    $u = pegawaiWa();
    $awal = (int) WhatsappPesan::max('id');
    $buat = fn () => Notifikasi::create(['user_id' => $u->id, 'jenis' => 'pengingat_siap', 'judul' => 'Segera tekan SIAP', 'isi' => 'Batas SIAP pukul 08.00.']);
    $buat();
    $buat();

    $log = WhatsappPesan::where('user_id', $u->id)->where('id', '>', $awal)->orderBy('id')->get();
    expect($log->pluck('status')->all())->toBe(['terkirim', 'dilewati'])
        ->and($log->last()->galat)->toContain('Duplikat');

    $this->travel(11)->minutes();
    $buat();
    expect(WhatsappPesan::where('user_id', $u->id)->latest('id')->first()->status)->toBe('terkirim');
});

test('pesan yang tertunda lebih dari 3 jam tidak dikirim lagi', function () {
    $u = pegawaiWa();
    $p = WhatsappPesan::create(['user_id' => $u->id, 'tujuan' => '6281234567801', 'teks' => 'lama', 'jenis' => 'pengingat_siap']);
    $p->forceFill(['created_at' => now()->subHours(4)])->save();

    KirimWhatsApp::dispatchSync($p->id);

    expect($p->fresh())->status->toBe('dilewati')->galat->toContain('Kedaluwarsa');
    Http::assertNothingSent();
});

test('gateway gagal beruntun memasang rem darurat; pesan ditahan lalu dikirim ulang saat dilanjutkan', function () {
    $wa = app(WhatsAppService::class);
    $u = pegawaiWa();
    $admin = User::where('role', Role::SuperAdmin)->first();

    $this->gagal = true;
    foreach (range(1, WhatsAppService::REM_GAGAL_BERUNTUN) as $i) {
        $wa->antrekan('62812345670'.$i, "Pesan $i", 'pengingat', $u->id);
    }

    expect(WhatsAppService::rem())->not->toBeNull()
        ->and(WhatsAppService::rem()['alasan'])->toContain('gagal mengirim')
        ->and(Notifikasi::where('user_id', $admin->id)->where('judul', 'Pengiriman WhatsApp dihentikan')->exists())->toBeTrue()
        // Pemberitahuan ke admin tidak ikut dikirim lewat WA
        ->and(WhatsappPesan::where('user_id', $admin->id)->exists())->toBeFalse();

    // Selama rem aktif pesan baru ditahan, gateway tidak dihubungi
    $this->gagal = false;
    $terkirim = Http::recorded()->count();
    $ditahan = $wa->antrekan('6281234567999', 'Saat rem', 'pengingat', $u->id);
    expect($ditahan->status)->toBe('ditahan')->and(Http::recorded()->count())->toBe($terkirim);

    // Dilanjutkan: pesan ditahan dikirim ulang
    [$ulang] = $wa->lepasRem();
    expect(WhatsAppService::rem())->toBeNull()
        ->and($ulang)->toBeGreaterThanOrEqual(1)
        ->and($ditahan->fresh()->status)->toBe('terkirim');
});

test('super admin dapat menghentikan dan melanjutkan pengiriman serta mengatur jeda', function () {
    $admin = User::where('role', Role::SuperAdmin)->first();
    $this->actingAs($admin);

    Livewire\Livewire::test('pages::admin.whatsapp')
        ->set('jedaMin', 10)->set('jedaMaks', 5)->call('simpanPengaman')->assertHasErrors('jedaMaks')
        ->set('jedaMaks', 25)->set('batasJam', 100)->call('simpanPengaman')->assertHasNoErrors()
        ->call('hentikanPengiriman')
        ->assertSee('Pengiriman WhatsApp dihentikan (rem darurat)')
        ->call('lanjutkanPengiriman')
        ->assertDontSee('Pengiriman WhatsApp dihentikan (rem darurat)');

    expect(WhatsAppService::jeda())->toBe([10, 25])->and(WhatsAppService::batasPengirimPerJam())->toBe(100);
});

test('kode masuk & lupa sandi personal dan bervariasi; verifikasi nomor baru tanpa identitas', function () {
    $u = pegawaiWa();
    foreach (['masuk' => 'Kode masuk BRIEF', 'sandi' => 'Kode atur ulang kata sandi BRIEF'] as $tujuan => $judul) {
        $hasil = collect(range(1, 25))->map(fn () => OtpWhatsAppService::teksKode($u, $tujuan, '482913'));
        foreach ($hasil as $teks) {
            expect($teks)->toContain($u->name)->toContain($u->jabatan->nama)->toContain('Kamis')->toContain('17 Desember 2026')
                ->toContain('07.45')->toContain('*'.$judul.'*')->toMatch('/\\*482913\\*/')->toContain('5 menit');
        }
        expect($hasil->unique()->count())->toBeGreaterThan(5);
    }

    $nomor = OtpWhatsAppService::teksKode($u, 'nomor', '482913');
    expect($nomor)->toContain('*482913*')->not->toContain($u->name)->not->toContain($u->jabatan->nama);
});
