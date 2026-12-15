<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

/** Reset kata sandi massal ke kata sandi standar (diketik admin) di Master Data → Pegawai. */
beforeEach(function () {
    $this->super = User::factory()->create(['role' => Role::SuperAdmin, 'password' => Hash::make('sandi-super')]);
    $this->admin = User::factory()->create(['role' => Role::Admin, 'password' => Hash::make('sandi-admin')]);
    $this->staf = User::factory()->create(['name' => 'Staf A', 'password' => Hash::make('lama-a'), 'remember_token' => 'tok-a']);
    $this->operator = User::factory()->create(['name' => 'Operator B', 'role' => Role::OperatorSurat, 'password' => Hash::make('lama-b')]);
    $this->nonaktif = User::factory()->create(['name' => 'Pensiun C', 'aktif' => false, 'password' => Hash::make('lama-c')]);
    DB::table('sessions')->insert(['id' => 's-a', 'user_id' => $this->staf->id, 'ip_address' => '1', 'user_agent' => 'x', 'payload' => '', 'last_activity' => time()]);
});

test('admin sekretariat mereset semua akun pegawai aktif, tidak termasuk admin, super admin, dan nonaktif', function () {
    $this->actingAs($this->admin);
    $c = Livewire::test('pages::admin.pegawai')->call('bukaReset')->assertSet('sheetReset', true)->assertSee('2 akun');

    // Wajib: kata sandi minimal 8, diulang sama, dan kata sandi admin benar
    $c->set('sandiBaru', 'pendek')->set('sandiBaru_confirmation', 'pendek')->set('sandiSaya', 'sandi-admin')->call('resetSandiMassal')->assertHasErrors('sandiBaru');
    $c->set('sandiBaru', 'Bengkalis2026')->set('sandiBaru_confirmation', 'beda12345')->call('resetSandiMassal')->assertHasErrors('sandiBaru');
    $c->set('sandiBaru_confirmation', 'Bengkalis2026')->set('sandiSaya', 'salah')->call('resetSandiMassal')->assertHasErrors('sandiSaya');
    expect(Hash::check('lama-a', $this->staf->fresh()->password))->toBeTrue();

    $c->set('sandiSaya', 'sandi-admin')->call('resetSandiMassal')->assertHasNoErrors()->assertSet('sheetReset', false);
    expect(Hash::check('Bengkalis2026', $this->staf->fresh()->password))->toBeTrue()
        ->and(Hash::check('Bengkalis2026', $this->operator->fresh()->password))->toBeTrue()
        ->and(Hash::check('lama-c', $this->nonaktif->fresh()->password))->toBeTrue()
        ->and(Hash::check('sandi-admin', $this->admin->fresh()->password))->toBeTrue()
        ->and(Hash::check('sandi-super', $this->super->fresh()->password))->toBeTrue()
        ->and($this->staf->fresh()->remember_token)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $this->staf->id)->exists())->toBeFalse()
        ->and(AuditLog::where('aksi', 'reset_sandi_massal')->first()?->data)->toMatchArray(['jumlah' => 2, 'cakupan' => 'semua']);

    // Masuk dengan kata sandi standar
    auth()->logout();
    $this->post('/login', ['email' => $this->staf->email, 'password' => 'Bengkalis2026'])->assertRedirect('/beranda');
});

test('super admin dapat mereset admin juga; cakupan filter hanya akun yang tampil', function () {
    $this->actingAs($this->super);
    Livewire::test('pages::admin.pegawai')->call('bukaReset')->assertSee('3 akun')
        ->set('cari', 'Staf A')->set('cakupanReset', 'filter')->assertSee('1 akun')
        ->set('sandiBaru', 'Standar2026')->set('sandiBaru_confirmation', 'Standar2026')->set('sandiSaya', 'sandi-super')
        ->call('resetSandiMassal')->assertHasNoErrors();
    expect(Hash::check('Standar2026', $this->staf->fresh()->password))->toBeTrue()
        ->and(Hash::check('lama-b', $this->operator->fresh()->password))->toBeTrue();

    Livewire::test('pages::admin.pegawai')->call('bukaReset')
        ->set('sandiBaru', 'Semua2026x')->set('sandiBaru_confirmation', 'Semua2026x')->set('sandiSaya', 'sandi-super')->call('resetSandiMassal');
    expect(Hash::check('Semua2026x', $this->admin->fresh()->password))->toBeTrue()
        ->and(Hash::check('sandi-super', $this->super->fresh()->password))->toBeTrue();
});

test('pegawai biasa tidak dapat membuka menu pegawai', function () {
    $this->actingAs($this->staf)->get('/admin/pegawai')->assertForbidden();
});
