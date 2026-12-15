<?php

use App\Models\AuditLog;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Masuk dengan kode OTP WhatsApp; tombol passkey dihapus dari form login.
 * Gateway WhatsApp dipalsukan (Http::fake), tidak ada pesan sungguhan.
 */
beforeEach(function () {
    RateLimiter::clear('login-wa-ip:127.0.0.1');
    $this->gatewayGagal = false;
    Http::fake(['wa.test/*' => fn () => $this->gatewayGagal
        ? Http::response(['message' => 'number not registered'], 400)
        : Http::response(['data' => ['key' => ['id' => 'WAID']]])]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    WhatsAppService::simpanApiKey('wag_uji');
    Pengaturan::set('wa.aktif', '1');
    $this->user = User::factory()->create(['name' => 'Staf WA', 'nip' => '199001012020011001', 'no_wa' => '0812-3456-7890']);
    // Kode terakhir yang dikirim ke gateway
    $this->kodeTerkirim = function (): ?string {
        $req = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), '/message/send-text'))->last();

        return $req && preg_match('/\*(\d{6})\*/', $req['text'], $m) ? $m[1] : null;
    };
});

test('form login tanpa passkey dan menampilkan masuk dengan WhatsApp bila gateway aktif', function () {
    $this->get('/login')->assertOk()
        ->assertDontSee('passkey', false)->assertDontSee('Sign in with a passkey')
        ->assertSee('Masuk dengan kode WhatsApp');

    Pengaturan::set('wa.aktif', '0');
    $this->get('/login')->assertOk()->assertDontSee('Masuk dengan kode WhatsApp');
    $this->get('/masuk/whatsapp')->assertOk()->assertSee('sedang tidak tersedia');
    $this->post('/masuk/whatsapp', ['akun' => '081234567890'])->assertSessionHasErrors('akun');
    Http::assertNothingSent();
});

test('kode dikirim ke WhatsApp terdaftar lalu dipakai masuk', function () {
    $this->get('/masuk/whatsapp')->assertOk()->assertSee('Nomor WhatsApp atau NIP');

    // Nomor ditulis dengan format lain tetap dikenali; kode dikirim ke nomor terdaftar
    $this->post('/masuk/whatsapp', ['akun' => '+62 812 3456 7890', 'remember' => '1'])->assertRedirect('/masuk/whatsapp/kode');
    $kode = ($this->kodeTerkirim)();
    expect($kode)->toMatch('/^\d{6}$/');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message/send-text') && $r['to'] === '6281234567890' && $r->header('key')[0] === 'wag_uji');

    // Log WhatsApp menyamarkan kode
    $log = WhatsappPesan::where('jenis', 'login_otp')->sole();
    expect($log)->status->toBe('terkirim')->user_id->toBe($this->user->id)
        ->and($log->teks)->toContain('******')->not->toContain($kode);

    $this->get('/masuk/whatsapp/kode')->assertOk()->assertSee('62812****7890');

    // Kode salah -> sisa percobaan; kode benar -> masuk ke beranda dan tercatat di log audit
    $this->post('/masuk/whatsapp/kode', ['code' => $kode === '000000' ? '111111' : '000000'])->assertSessionHasErrors(['code' => 'Kode salah. Sisa 4 percobaan.']);
    $this->assertGuest();
    $this->post('/masuk/whatsapp/kode', ['code' => $kode])->assertRedirect('/beranda');
    $this->assertAuthenticatedAs($this->user);
    expect(AuditLog::where('aksi', 'login_whatsapp')->where('user_id', $this->user->id)->exists())->toBeTrue();

    // Kode sekali pakai
    auth()->logout();
    $this->post('/masuk/whatsapp/kode', ['code' => $kode])->assertRedirect('/masuk/whatsapp');
    $this->assertGuest();
});

test('NIP juga dapat dipakai; akun tanpa nomor WA atau nonaktif ditolak tanpa mengirim pesan', function () {
    $this->post('/masuk/whatsapp', ['akun' => '199001012020011001'])->assertRedirect('/masuk/whatsapp/kode');
    expect(($this->kodeTerkirim)())->not->toBeNull();

    Http::fake(); // kosongkan catatan permintaan
    $tanpaWa = User::factory()->create(['nip' => '199202022020022002', 'no_wa' => null]);
    $nonaktif = User::factory()->create(['no_wa' => '081299990000', 'aktif' => false]);
    foreach (['199202022020022002', '081299990000', '085500000000', 'bukan-nomor'] as $akun) {
        $this->post('/masuk/whatsapp', ['akun' => $akun])->assertSessionHasErrors('akun');
    }
    Http::assertNothingSent();
});

test('kode kedaluwarsa setelah 5 menit dan hangus setelah 5 kali salah', function () {
    $this->post('/masuk/whatsapp', ['akun' => '081234567890']);
    $kode = ($this->kodeTerkirim)();
    $this->travel(6)->minutes();
    $this->post('/masuk/whatsapp/kode', ['code' => $kode])->assertRedirect('/masuk/whatsapp')->assertSessionHasErrors(['akun' => 'Kode sudah kedaluwarsa. Minta kode baru.']);
    $this->assertGuest();

    $this->post('/masuk/whatsapp', ['akun' => '081234567890'])->assertRedirect('/masuk/whatsapp/kode');
    $kode = ($this->kodeTerkirim)();
    $salah = $kode === '000000' ? '111111' : '000000';
    foreach (range(1, 4) as $i) {
        $this->post('/masuk/whatsapp/kode', ['code' => $salah])->assertSessionHasErrors('code');
    }
    $this->post('/masuk/whatsapp/kode', ['code' => $salah])->assertRedirect('/masuk/whatsapp')->assertSessionHasErrors(['akun' => 'Kode salah 5 kali. Minta kode baru.']);
    $this->post('/masuk/whatsapp/kode', ['code' => $kode])->assertRedirect('/masuk/whatsapp');
    $this->assertGuest();
});

test('permintaan kode dibatasi: jeda 60 detik, 3 kali per 10 menit; kirim ulang memakai akun di sesi', function () {
    $this->post('/masuk/whatsapp', ['akun' => '081234567890'])->assertRedirect('/masuk/whatsapp/kode');
    $pertama = ($this->kodeTerkirim)();
    $this->post('/masuk/whatsapp', ['akun' => '081234567890'])->assertSessionHasErrors('akun');
    $this->post('/masuk/whatsapp/ulang')->assertSessionHasErrors('code');

    $this->travel(61)->seconds();
    $this->post('/masuk/whatsapp/ulang')->assertRedirect('/masuk/whatsapp/kode')->assertSessionHas('status');
    $kedua = ($this->kodeTerkirim)();
    $this->travel(61)->seconds();
    $this->post('/masuk/whatsapp/ulang')->assertRedirect('/masuk/whatsapp/kode');
    $this->travel(61)->seconds();
    $this->post('/masuk/whatsapp/ulang')->assertSessionHasErrors(['code' => 'Sudah 3 kali meminta kode. Coba lagi dalam 7 menit.']);
    expect(WhatsappPesan::where('jenis', 'login_otp')->count())->toBe(3);

    // Hanya kode terakhir yang berlaku
    $terakhir = ($this->kodeTerkirim)();
    if ($pertama !== $terakhir) {
        $this->post('/masuk/whatsapp/kode', ['code' => $pertama])->assertSessionHasErrors('code');
    }
    $this->post('/masuk/whatsapp/kode', ['code' => $terakhir])->assertRedirect('/beranda');
    $this->assertAuthenticatedAs($this->user);
});

test('gateway gagal: pengguna diberi tahu dan kegagalan tercatat', function () {
    $this->gatewayGagal = true;
    $this->post('/masuk/whatsapp', ['akun' => '081234567890'])->assertSessionHasErrors('akun');
    expect(WhatsappPesan::where('jenis', 'login_otp')->sole()->status)->toBe('gagal');
    $this->get('/masuk/whatsapp/kode')->assertRedirect('/masuk/whatsapp');
});

test('akun dengan autentikasi dua faktor tetap melewati tantangan 2FA', function () {
    $this->user->forceFill(['two_factor_secret' => encrypt('RAHASIA'), 'two_factor_recovery_codes' => encrypt(json_encode(['a'])), 'two_factor_confirmed_at' => now()])->save();
    $this->post('/masuk/whatsapp', ['akun' => '081234567890']);
    $this->post('/masuk/whatsapp/kode', ['code' => ($this->kodeTerkirim)()])
        ->assertRedirect(route('two-factor.login'))->assertSessionHas('login.id', $this->user->id);
    $this->assertGuest();
});

test('pengguna yang sudah masuk tidak dapat membuka halaman masuk WhatsApp', function () {
    $this->actingAs($this->user)->get('/masuk/whatsapp')->assertRedirect();
});
