<?php

use App\Models\DisposisiSurat;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\SuratMasuk;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\LembarDisposisiService;
use App\Services\WhatsAppService;
use App\Support\Akses;
use App\Support\Menu;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * E-Arsip: operator surat (staf ber-peran operator_surat) menginput surat →
 * atasan operator memaraf → Kadis mendisposisi → diteruskan berjenjang sampai staf.
 * Staf hanya dapat mengakses E-Arsip bila diberi akses.
 */
test('alur E-Arsip: input operator, paraf, disposisi berjenjang, dan akses staf', function () {
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);

    // Contoh seeder dibuat saat gateway belum dikonfigurasi → WA dicatat "tidak dikirim" beserta alasannya
    expect(WhatsappPesan::where('status', 'dilewati')->where('galat', 'Gateway WhatsApp belum dikonfigurasi.')->exists())->toBeTrue();

    // Aktifkan WA gateway (dipalsukan) untuk alur berikut
    Http::fake(['wa.test/*' => Http::response(['status' => true])]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    WhatsAppService::simpanApiKey('wag_uji');
    Pengaturan::set('wa.aktif', '1');
    // Seeder tidak mengisi nomor WA; beri nomor uji (gateway dipalsukan)
    User::all()->each(fn (User $u) => $u->update(['no_wa' => '0812'.str_pad((string) $u->id, 8, '0', STR_PAD_LEFT)]));

    $masuk = function (string $email): User {
        Akses::reset();
        session()->forget('jabatan_aktif');
        $u = User::where('email', $email)->firstOrFail();
        test()->actingAs($u);

        return $u;
    };
    $menuArsip = fn () => collect(Menu::grup())->pluck('items')->flatten(1)->pluck('route')->contains('arsip.index');

    $ksUm = Jabatan::where('nama', 'Kepala Subbagian Umum & Kepegawaian')->firstOrFail();
    $sek = Jabatan::where('kode', 'SEKRETARIS')->firstOrFail();

    // --- Akses: staf tanpa akses tidak melihat menu & ditolak; staf ber-akses & pejabat boleh
    $masuk('staf@brief.test');
    expect($menuArsip())->toBeFalse();
    $this->get('/e-arsip')->assertForbidden();

    $masuk('staf.umum@brief.test');
    expect($menuArsip())->toBeTrue();
    $this->get('/e-arsip')->assertOk();
    $this->get('/e-arsip/surat-baru')->assertForbidden();

    $masuk('kasubbag.umum@brief.test');
    expect($menuArsip())->toBeTrue();
    $this->get('/e-arsip')->assertOk();
    $this->get('/e-arsip/surat-baru')->assertForbidden();

    $operator = $masuk('operator.surat@brief.test');
    $this->get('/e-arsip')->assertOk();
    $this->get('/e-arsip/surat-baru')->assertOk();

    // --- 1. Operator menginput surat → paraf atasan langsung operator (Kasubbag Umum)
    Livewire::test('pages::brief.arsip-form')
        ->set('pengirim', 'Dinas PUPR Kab. Bengkalis')
        ->set('nomor_surat', '600/PUPR/2026/77')
        ->set('tanggal_surat', today()->subDay()->toDateString())
        ->set('tanggal_terima', today()->toDateString())
        ->set('perihal', 'Permohonan data perizinan bangunan gedung')
        ->set('sifat', 'segera')
        ->set('file', UploadedFile::fake()->create('surat-pupr.pdf', 120, 'application/pdf'))
        ->call('simpan')
        ->assertHasNoErrors();

    $surat = SuratMasuk::where('nomor_surat', '600/PUPR/2026/77')->firstOrFail();
    expect($surat->operator_user_id)->toBe($operator->id)
        ->and($surat->verifikator_jabatan_id)->toBe($ksUm->id)
        ->and($surat->no_agenda)->toBe('004/SM/'.now()->year);
    Storage::disk('local')->assertExists($surat->file_path);
    expect(Notifikasi::where('jabatan_id', $ksUm->id)->where('judul', 'Surat masuk perlu paraf')->exists())->toBeTrue();
    $waParaf = $surat->whatsappUntuk('arsip_paraf');
    expect($waParaf?->status)->toBe('terkirim')
        ->and($waParaf->user_id)->toBe($ksUm->pemegang()->id)
        ->and($waParaf->tujuan)->toStartWith('62');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://wa.test/message/send-text' && $r->hasHeader('key', 'wag_uji')
        && $r['session'] === 'brief' && str_contains($r['text'], $surat->no_agenda));

    // Pejabat yang tidak terkait belum boleh melihat surat
    $masuk('ketua.berusaha@brief.test');
    $this->get("/e-arsip/{$surat->id}")->assertForbidden();
    $this->get("/e-arsip/{$surat->id}/berkas")->assertForbidden();

    // --- 2. Kasubbag Umum memaraf
    $masuk('kasubbag.umum@brief.test');
    $this->get("/e-arsip/{$surat->id}/berkas")->assertOk();
    Livewire::test('pages::brief.arsip-detail', ['surat' => $surat->fresh()])
        ->assertSee('Paraf & teruskan', false)
        ->set('catatanParaf', 'Mohon disposisi.')
        ->call('paraf');
    expect($surat->fresh()->paraf_at)->not->toBeNull()
        ->and($surat->fresh()->whatsappUntuk('arsip_kadis')?->status)->toBe('terkirim');

    // Setelah diparaf, operator tidak dapat mengubah surat
    $masuk('operator.surat@brief.test');
    $this->get("/e-arsip/{$surat->id}/ubah")->assertForbidden();

    // --- 3. Kepala Dinas mendisposisi ke Sekretaris
    $masuk('kadis@brief.test');
    Livewire::test('pages::brief.arsip-detail', ['surat' => $surat->fresh()])
        ->assertSee('Disposisi kepada')
        ->assertSee($sek->nama)
        ->call('disposisi')
        ->assertHasErrors('target')
        ->set('target.j'.$sek->id, true)
        ->set('harapan.0', true)
        ->set('catatanDisposisi', 'Segera siapkan data.')
        ->call('disposisi')
        ->assertHasNoErrors();
    $surat->refresh();
    expect($surat->disposisi_at)->not->toBeNull()
        ->and($surat->harapan)->toBe(['Tindak lanjuti sesuai ketentuan/prosedur']);
    $dSek = $surat->disposisi()->firstOrFail();
    expect($dSek->ke_jabatan_id)->toBe($sek->id)->and($dSek->ke_user_id)->toBeNull()
        ->and($dSek->whatsappUntuk('disposisi')?->user_id)->toBe($sek->pemegang()->id);

    // --- 4. Sekretaris meneruskan ke Kasubbag Umum (melekat jabatan)
    $masuk('sekretaris@brief.test');
    Livewire::test('pages::brief.arsip-detail', ['surat' => $surat->fresh()])
        ->assertSee('Disposisi untuk Anda')
        ->set('terusan.j'.$ksUm->id, true)
        ->set('catatanTerusan', 'Tolong tindak lanjuti.')
        ->call('teruskan')
        ->assertHasNoErrors();
    $dKs = DisposisiSurat::where('parent_id', $dSek->id)->firstOrFail();
    expect($dKs->ke_jabatan_id)->toBe($ksUm->id)->and($dSek->fresh()->dibaca_at)->not->toBeNull();

    // --- 5. Kasubbag Umum meneruskan ke staf: hanya staf ber-akses E-Arsip yang dapat dipilih
    $stafUmum = User::where('email', 'staf.umum@brief.test')->firstOrFail();
    $tanpaAkses = User::where('jabatan_id', $stafUmum->jabatan_id)->where('akses_earsip', false)->where('role', 'pegawai')->firstOrFail();
    $masuk('kasubbag.umum@brief.test');
    Livewire::test('pages::brief.arsip-detail', ['surat' => $surat->fresh()])
        ->assertSee($stafUmum->name)
        ->assertDontSee($tanpaAkses->name)
        ->set('terusan.u'.$tanpaAkses->id, true)
        ->call('teruskan')
        ->assertHasErrors('terusan')
        ->set('terusan', ['u'.$stafUmum->id => true])
        ->call('teruskan')
        ->assertHasNoErrors();
    $dStaf = DisposisiSurat::where('parent_id', $dKs->id)->firstOrFail();
    expect($dStaf->ke_user_id)->toBe($stafUmum->id)
        ->and($dStaf->whatsappUntuk('disposisi')?->user_id)->toBe($stafUmum->id);

    // --- 6. Staf ber-akses membalas & menandai selesai; staf tanpa akses tetap ditolak
    $masuk('staf.umum@brief.test');
    $this->get("/e-arsip/{$surat->id}")->assertOk();
    Livewire::test('pages::brief.arsip-detail', ['surat' => $surat->fresh()])
        ->set('balasan', 'Data sudah disiapkan dan dikirim ke Sekretaris.')
        ->call('kirimBalasan')
        ->call('selesai', true);
    expect($dStaf->fresh()->selesai_at)->not->toBeNull()->and($dStaf->fresh()->balasan)->not->toBeNull();

    $masuk($tanpaAkses->email);
    $this->get("/e-arsip/{$surat->id}")->assertForbidden();

    // --- 7. Kadis tidak dapat membatalkan disposisi yang sudah diteruskan; lembar disposisi dapat dicetak
    $masuk('kadis@brief.test');
    Livewire::test('pages::brief.arsip-detail', ['surat' => $surat->fresh()])->call('batalDisposisi')->assertHasErrors('batal');
    $contoh = SuratMasuk::whereNotNull('disposisi_at')->where('id', '!=', $surat->id)->firstOrFail();
    $this->get("/e-arsip/{$contoh->id}/lembar-disposisi")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    // Pindaian surat WebP (hasil kompresi di browser) tetap tergabung ke PDF lembar disposisi
    $gd = imagecreatetruecolor(400, 560);
    imagefill($gd, 0, 0, imagecolorallocate($gd, 255, 255, 255));
    ob_start();
    imagewebp($gd, null, 80);
    Storage::disk('local')->put('surat/uji/pindaian.webp', ob_get_clean());
    $contoh->update(['file_path' => 'surat/uji/pindaian.webp', 'file_nama' => 'pindaian.webp']);
    expect(app(LembarDisposisiService::class)->buat($contoh->fresh()))->tergabung->toBeTrue()->peringatan->toBeNull();

    // --- 8. Halaman WhatsApp Gateway hanya untuk Super Admin
    $masuk('admin@brief.test');
    $this->get('/admin/whatsapp')->assertForbidden();
    $masuk('superadmin@brief.test');
    $this->get('/admin/whatsapp')->assertOk()->assertSee('Log pengiriman');
});

test('WA gateway v5: alasan dilewati, API key wajib, galat permanen, dan pairing session', function () {
    Http::fake([
        'wa.test/message/send-text' => Http::sequence()
            ->push(['data' => ['key' => ['id' => '3EB0C4F1A2B3D4E5']]])
            ->push(['message' => '6281111111111 is not registered on WhatsApp'], 400),
        'wa.test/session/start' => Http::sequence()
            ->push(['message' => 'Session already exist'], 400)
            ->push(['qr' => '2@abcQR']),
        'wa.test/session/brief' => function (Request $r) {
            static $cek = 0;
            if ($r->method() === 'DELETE') {
                return Http::response(['success' => true, 'data' => ['session' => 'brief', 'deletedAt' => now()->toIso8601String()]]);
            }
            $terhubung = ++$cek > 2; // dua cek pertama belum tertaut, berikutnya sudah di-scan

            return Http::response(['data' => ['status' => $terhubung ? 'connected' : 'disconnected', 'connection' => ['isConnected' => $terhubung]]]);
        },
    ]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    $wa = app(WhatsAppService::class);
    $u = User::factory()->create(['no_wa' => '081234567890']);

    // Tanpa API key gateway v5 dianggap belum dikonfigurasi
    expect(WhatsAppService::terkonfigurasi())->toBeFalse()
        ->and($wa->antrekanKeUser($u, 'uji')->galat)->toBe('Gateway WhatsApp belum dikonfigurasi.');

    WhatsAppService::simpanApiKey('wag_uji');
    expect(WhatsAppService::apiKey())->toBe('wag_uji')
        ->and(Pengaturan::get('wa.api_key'))->not->toBe('wag_uji') // tersimpan terenkripsi
        ->and($wa->antrekanKeUser($u, 'uji')->galat)->toBe('Notifikasi WhatsApp sedang dinonaktifkan.');

    Pengaturan::set('wa.aktif', '1');
    $tanpaNomor = User::factory()->create(['no_wa' => null]);
    expect($wa->antrekanKeUser($tanpaNomor, 'uji')->galat)->toContain('belum diisi');

    $ok = $wa->antrekanKeUser($u, 'uji');
    expect($ok->status)->toBe('terkirim')->and($ok->gateway_id)->toBe('3EB0C4F1A2B3D4E5');

    // Nomor tidak terdaftar (400) → langsung gagal, tidak dicoba ulang
    $tidakTerdaftar = User::factory()->create(['no_wa' => '081111111111']);
    $gagal = $wa->antrekanKeUser($tidakTerdaftar, 'uji');
    expect($gagal->status)->toBe('gagal')->and($gagal->percobaan)->toBe(1)->and($gagal->galat)->toContain('not registered');

    // Pairing: session sudah ada tapi belum terhubung → DELETE /session/brief lalu start ulang → QR
    $super = User::factory()->create(['role' => 'super_admin']);
    $this->actingAs($super);
    Livewire::test('pages::admin.whatsapp')
        ->call('bukaPairing')
        ->assertSet('statusPairing', 'waiting')
        ->assertSet('qr', '2@abcQR')
        ->call('pantauPairing')
        ->assertSet('statusPairing', 'connected');
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && $r->url() === 'https://wa.test/session/brief');
    expect(WhatsAppService::formatNomor('0812-3456-7890'))->toBe('6281234567890');
});
