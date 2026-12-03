<?php

use App\Enums\Role;
use App\Models\Jabatan;
use App\Models\Unit;
use App\Models\User;
use Livewire\Livewire;

/** Master Pegawai: filter jabatan, peran, status kepegawaian (selain cari, unit, aktif). */
test('daftar pegawai dapat difilter jabatan, peran, dan status kepegawaian', function () {
    $unit = Unit::create(['nama' => 'Subbagian Umum', 'jenis' => 'subbagian']);
    $lain = Unit::create(['nama' => 'Bidang Pelayanan', 'jenis' => 'bidang']);
    $arsiparis = Jabatan::create(['nama' => 'Arsiparis', 'jenjang' => 'staf', 'unit_id' => $unit->id]);
    $analis = Jabatan::create(['nama' => 'Analis Perizinan', 'jenjang' => 'staf', 'unit_id' => $lain->id]);

    $operator = User::factory()->create(['name' => 'Operator Satu', 'jabatan_id' => $arsiparis->id, 'role' => Role::OperatorSurat, 'status_kepegawaian' => 'PNS']);
    $akses = User::factory()->create(['name' => 'Staf Akses', 'jabatan_id' => $analis->id, 'akses_earsip' => true, 'status_kepegawaian' => 'PPPK']);
    $biasa = User::factory()->create(['name' => 'Staf Biasa', 'jabatan_id' => $analis->id, 'status_kepegawaian' => 'Non-ASN']);
    $tanpa = User::factory()->create(['name' => 'Tanpa Jabatan', 'jabatan_id' => null, 'status_kepegawaian' => 'PNS']);
    $admin = User::factory()->create(['name' => 'Admin Sekretariat', 'role' => Role::Admin]);

    $this->actingAs($admin);
    $nama = fn ($c) => $c->instance()->pegawai->pluck('name')->sort()->values()->all();
    $c = Livewire::test('pages::admin.pegawai');

    $c->set('jabatan', (string) $analis->id);
    expect($nama($c))->toBe(['Staf Akses', 'Staf Biasa']);

    $c->set('jabatan', 'tanpa');
    expect($nama($c))->toBe(['Admin Sekretariat', 'Tanpa Jabatan']);

    $c->set('jabatan', '')->set('peran', 'operator_surat');
    expect($nama($c))->toBe(['Operator Satu']);

    $c->set('peran', 'earsip');
    expect($nama($c))->toBe(['Operator Satu', 'Staf Akses']);

    $c->set('peran', '')->set('kepegawaian', 'PNS');
    expect($nama($c))->toContain('Operator Satu', 'Tanpa Jabatan')->not->toContain('Staf Akses', 'Staf Biasa');

    // Filter unit mempersempit pilihan jabatan & melepas jabatan di luar unit
    $c->set('kepegawaian', '')->set('jabatan', (string) $analis->id)->set('unit', (string) $unit->id);
    expect($c->get('jabatan'))->toBe('')
        ->and($c->instance()->opsiJabatan->pluck('id')->all())->toBe([$arsiparis->id]);

    $c->set('peran', 'pegawai')->assertSee('Tidak ada pegawai yang cocok')
        ->call('resetFilter')->assertSet('unit', '')->assertSet('peran', '')->assertSee('Staf Biasa');
});
