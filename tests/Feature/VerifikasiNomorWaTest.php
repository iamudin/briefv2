<?php

use App\Models\AuditLog;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\WhatsAppService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/**
 * Ganti nomor WhatsApp di Profil wajib diverifikasi dengan kode yang dikirim ke nomor baru.
 * Gateway WhatsApp dipalsukan (Http::fake), tidak ada pesan sungguhan.
 */
beforeEach(function () {
    Http::fake(['wa.test/*' => Http::response(['data' => ['key' => ['id' => 'WAID']]])]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    WhatsAppService::simpanApiKey('wag_uji');
    Pengaturan::set('wa.aktif', '1');
    $this->user = User::factory()->create(['no_wa' => '081234567890']);
    RateLimiter::clear('login-wa-jeda:nomor:'.$this->user->id);
    RateLimiter::clear('login-wa-akun:nomor:'.$this->user->id);
    $this->kodeTerkirim = function (): ?string {
        $req = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), '/message/send-text'))->last();

        return $req && preg_match('/\*(\d{6})\*/', $req['text'], $m) ? $m[1] : null;
    };
    $this->actingAs($this->user);
});

test('nomor baru baru tersimpan setelah kode yang dikirim ke nomor baru benar', function () {
    $lw = Livewire::test('pages::settings.profile')
        ->set('name', 'Nama Baru')
        ->set('no_wa', '085200001111')
        ->call('updateProfileInformation')
        ->assertHasNoErrors()
        ->assertSee('Kode verifikasi dikirim ke');

    // Nama tersimpan, nomor belum berubah; kode dikirim ke nomor BARU
    expect($this->user->refresh())->name->toBe('Nama Baru')->no_wa->toBe('081234567890');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/message/send-text') && $r['to'] === '6285200001111');
    expect(WhatsappPesan::where('jenis', 'nomor_otp')->sole()->teks)->toContain('******');

    $kode = ($this->kodeTerkirim)();
    $salah = $kode === '000000' ? '111111' : '000000';
    $lw->set('kodeWa', $salah)->call('verifikasiWa')->assertHasErrors('kodeWa');
    expect($this->user->refresh()->no_wa)->toBe('081234567890');

    $lw->set('kodeWa', $kode)->call('verifikasiWa')->assertHasNoErrors()->assertDontSee('Kode verifikasi dikirim ke');
    expect($this->user->refresh()->no_wa)->toBe('085200001111')
        ->and(AuditLog::where('aksi', 'ganti_nomor_wa')->exists())->toBeTrue();

    // Kode sekali pakai
    $lw->set('kodeWa', $kode)->call('verifikasiWa')->assertHasErrors('kodeWa');
});

test('nomor yang tidak berubah atau dihapus tidak perlu kode', function () {
    Livewire::test('pages::settings.profile')
        ->set('no_wa', '6281234567890')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();
    Http::assertNothingSent();

    Livewire::test('pages::settings.profile')
        ->set('no_wa', '')
        ->call('updateProfileInformation')
        ->assertHasNoErrors();
    expect($this->user->refresh()->no_wa)->toBeNull();
    Http::assertNothingSent();
});

test('nomor milik akun lain ditolak dan gateway nonaktif tidak bisa ganti nomor', function () {
    User::factory()->create(['no_wa' => '0852-0000-1111']);
    Livewire::test('pages::settings.profile')
        ->set('no_wa', '6285200001111')
        ->call('updateProfileInformation')
        ->assertHasErrors('no_wa');

    Pengaturan::set('wa.aktif', '0');
    Livewire::test('pages::settings.profile')
        ->set('no_wa', '085299998888')
        ->call('updateProfileInformation')
        ->assertHasErrors('no_wa');

    expect($this->user->refresh()->no_wa)->toBe('081234567890');
    Http::assertNothingSent();
});

test('batal membuang kode yang menunggu dan mengembalikan nomor lama di form', function () {
    Livewire::test('pages::settings.profile')
        ->set('no_wa', '085200001111')
        ->call('updateProfileInformation')
        ->assertSee('Kode verifikasi dikirim ke')
        ->call('batalWa')
        ->assertSet('no_wa', '081234567890')
        ->assertDontSee('Kode verifikasi dikirim ke')
        ->set('kodeWa', (string) ($this->kodeTerkirim)())
        ->call('verifikasiWa')
        ->assertHasErrors('kodeWa');

    expect($this->user->refresh()->no_wa)->toBe('081234567890');
});
