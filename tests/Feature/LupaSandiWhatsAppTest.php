<?php

use App\Models\AuditLog;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/** Lupa kata sandi lewat kode OTP WhatsApp. Gateway dipalsukan (Http::fake). */
beforeEach(function () {
    RateLimiter::clear('login-wa-ip:127.0.0.1');
    Http::fake(['wa.test/*' => Http::response(['data' => ['key' => ['id' => 'WAID']]])]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    WhatsAppService::simpanApiKey('wag_uji');
    Pengaturan::set('wa.aktif', '1');
    $this->user = User::factory()->create(['name' => 'Staf Lupa', 'nip' => '199001012020011001', 'no_wa' => '081234567890', 'password' => Hash::make('sandi-lama-123')]);
    $this->kodeTerkirim = function (): ?string {
        $req = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), '/message/send-text'))->last();

        return $req && preg_match('/\*(\d{6})\*/', $req['text'], $m) ? $m[1] : null;
    };
});

test('halaman lupa kata sandi menawarkan atur ulang lewat WhatsApp bila gateway aktif', function () {
    $this->get('/forgot-password')->assertOk()->assertSee('Atur ulang lewat kode WhatsApp');
    Pengaturan::set('wa.aktif', '0');
    $this->get('/forgot-password')->assertOk()->assertDontSee('Atur ulang lewat kode WhatsApp');
    $this->get('/lupa-sandi/whatsapp')->assertOk()->assertSee('Atur ulang lewat WhatsApp sedang tidak tersedia');
});

test('kode WhatsApp lalu kata sandi baru: sesi lain dicabut dan bisa masuk dengan sandi baru', function () {
    // Sesi lain milik akun ini (mis. perangkat yang hilang)
    DB::table('sessions')->insert(['id' => 'sesi-lain', 'user_id' => $this->user->id, 'ip_address' => '10.0.0.9', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
    $this->user->forceFill(['remember_token' => 'token-lama'])->save();

    $this->get('/lupa-sandi/whatsapp')->assertOk()->assertSee('Nomor WhatsApp atau NIP')->assertDontSee('Ingat saya');
    $this->post('/lupa-sandi/whatsapp', ['akun' => '199001012020011001'])->assertRedirect('/lupa-sandi/whatsapp/kode');
    $kode = ($this->kodeTerkirim)();
    expect(WhatsappPesan::where('jenis', 'sandi_otp')->sole())->status->toBe('terkirim')->teks->toContain('Kode atur ulang kata sandi BRIEF')->not->toContain($kode);

    // Tanpa kode yang benar, halaman kata sandi baru tidak dapat dibuka
    $this->get('/lupa-sandi/whatsapp/sandi')->assertRedirect('/lupa-sandi/whatsapp');
    $this->post('/lupa-sandi/whatsapp/kode', ['code' => $kode])->assertRedirect('/lupa-sandi/whatsapp/sandi');
    $this->get('/lupa-sandi/whatsapp/sandi')->assertOk()->assertSee('Staf Lupa');

    // Konfirmasi tidak cocok ditolak; sandi lama tetap
    $this->post('/lupa-sandi/whatsapp/sandi', ['password' => 'sandi-baru-456', 'password_confirmation' => 'lain'])->assertSessionHasErrors('password');
    expect(Hash::check('sandi-lama-123', $this->user->fresh()->password))->toBeTrue();

    $this->post('/lupa-sandi/whatsapp/sandi', ['password' => 'sandi-baru-456', 'password_confirmation' => 'sandi-baru-456'])
        ->assertRedirect('/login')->assertSessionHas('status');
    $u = $this->user->fresh();
    expect(Hash::check('sandi-baru-456', $u->password))->toBeTrue()
        ->and($u->remember_token)->not->toBe('token-lama')
        ->and(DB::table('sessions')->where('user_id', $u->id)->exists())->toBeFalse()
        ->and(AuditLog::where('aksi', 'reset_sandi_whatsapp')->exists())->toBeTrue();
    $this->assertGuest();

    // Sekali pakai: tidak bisa mengganti lagi tanpa kode baru
    $this->get('/lupa-sandi/whatsapp/sandi')->assertRedirect('/lupa-sandi/whatsapp');

    // Masuk dengan sandi baru
    $this->post('/login', ['email' => $u->email, 'password' => 'sandi-baru-456'])->assertRedirect('/beranda');
    $this->assertAuthenticatedAs($u);
});

test('izin ganti kata sandi habis 10 menit setelah kode benar', function () {
    $this->post('/lupa-sandi/whatsapp', ['akun' => '081234567890']);
    $this->post('/lupa-sandi/whatsapp/kode', ['code' => ($this->kodeTerkirim)()])->assertRedirect('/lupa-sandi/whatsapp/sandi');
    $this->travel(11)->minutes();
    $this->post('/lupa-sandi/whatsapp/sandi', ['password' => 'sandi-baru-456', 'password_confirmation' => 'sandi-baru-456'])
        ->assertRedirect('/lupa-sandi/whatsapp')->assertSessionHasErrors('akun');
    expect(Hash::check('sandi-lama-123', $this->user->fresh()->password))->toBeTrue();
});

test('kode lupa sandi tidak berlaku untuk masuk, dan sebaliknya', function () {
    $this->post('/lupa-sandi/whatsapp', ['akun' => '081234567890']);
    $kodeSandi = ($this->kodeTerkirim)();
    $this->post('/masuk/whatsapp/kode', ['code' => $kodeSandi])->assertRedirect('/masuk/whatsapp');
    $this->assertGuest();

    $this->post('/masuk/whatsapp', ['akun' => '081234567890'])->assertRedirect('/masuk/whatsapp/kode');
    $kodeMasuk = ($this->kodeTerkirim)();
    $this->post('/lupa-sandi/whatsapp/kode', ['code' => $kodeMasuk === $kodeSandi ? '000000' : $kodeMasuk])->assertSessionHasErrors('code');
    $this->post('/masuk/whatsapp/kode', ['code' => $kodeMasuk])->assertRedirect('/beranda');
});

test('pengguna yang sudah masuk tidak dapat membuka lupa kata sandi WhatsApp', function () {
    $this->actingAs($this->user)->get('/lupa-sandi/whatsapp')->assertRedirect();
});
