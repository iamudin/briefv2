<?php

use App\Enums\Role;
use App\Models\ButirTugasRutin;
use App\Models\Jabatan;
use App\Models\Tugas;
use App\Models\Unit;
use App\Models\User;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Menu;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

/**
 * Tupoksi semua pegawai dikelola admin: melekat pada jabatan, langsung berlaku tanpa pengajuan,
 * dan pejabat tidak lagi punya formulir setup.
 */
beforeEach(function () {
    $this->travelTo(Date::parse('next monday 06:30'));
    $unit = Unit::create(['nama' => 'Bidang Pelayanan', 'jenis' => 'bidang']);
    $j = fn (string $nama, string $jenjang, ?Jabatan $atasan) => Jabatan::create(['nama' => $nama, 'jenjang' => $jenjang, 'unit_id' => $unit->id, 'atasan_id' => $atasan?->id]);
    $this->jKadis = $j('Kepala Dinas', 'kadis', null);
    $this->jKabid = $j('Kepala Bidang Pelayanan', 'eselon3', $this->jKadis);
    $this->jKetua = $j('Ketua Tim Perizinan', 'jf_muda', $this->jKabid);
    $this->jStaf = $j('Analis Perizinan', 'staf', $this->jKetua);
    $u = fn (string $nama, Jabatan $jab) => User::factory()->create(['name' => $nama, 'jabatan_id' => $jab->id]);
    $this->kabid = $u('Kabid Uji', $this->jKabid);
    $this->ketua = $u('Ketua Uji', $this->jKetua);
    $this->staf1 = $u('Staf Satu', $this->jStaf);
    $this->staf2 = $u('Staf Dua', $this->jStaf);
    $this->admin = User::factory()->create(['name' => 'Admin Uji', 'role' => Role::Admin]);
    $this->masuk = function (User $u) {
        Akses::reset();
        session()->forget('jabatan_aktif');
        $this->actingAs($u);
    };
    $this->terbit = fn () => app(TugasService::class)->terbitkanRutin(now());
});

test('admin mengatur tupoksi semua jenjang dan langsung terbit sebagai tugas rutin', function () {
    ($this->masuk)($this->admin);
    $c = Livewire::test('pages::admin.tupoksi')
        ->assertSee('Analis Perizinan')->assertSee('Staf Satu')->assertDontSee('>Kepala Dinas<', false)
        ->call('buka', $this->jStaf->id)->assertSet('sheet', true)
        ->set('form.uraian', 'Verifikasi berkas masuk')->set('form.output', 'Berkas terverifikasi')->set('form.tenggat', '11:00')
        ->call('simpan')->assertHasNoErrors()
        // butir kembar pada jabatan yang sama ditolak
        ->set('form.uraian', 'Verifikasi berkas masuk')->set('form.output', 'x')->call('simpan')->assertHasErrors('form.uraian')
        // mingguan wajib hari kerja yang valid
        ->set('form.uraian', 'Rekap mingguan')->set('form.output', 'Rekap')->set('form.frekuensi', 'mingguan')->set('form.hari', 6)
        ->call('simpan')->assertHasErrors('form.hari')
        ->set('form.hari', 5)->call('simpan')->assertHasNoErrors();
    expect(ButirTugasRutin::where('uraian', 'Verifikasi berkas masuk')->first())->tenggat->toBe('11.00')->status->toBe('aktif');

    // Eselon III & Ketua Tim pun diatur di sini
    foreach ([[$this->jKabid, 'Evaluasi capaian bidang'], [$this->jKetua, 'Pantau capaian tim']] as [$jab, $uraian]) {
        $c->call('buka', $jab->id)->set('form.uraian', $uraian)->set('form.output', 'Catatan')->call('simpan')->assertHasNoErrors();
    }

    // Senin: butir harian terbit (2 staf + Ketua Tim + Kabid), butir Jumat belum; dijalankan ulang tidak dobel
    expect(($this->terbit)())->toBe(4)->and(($this->terbit)())->toBe(0);
    $t = Tugas::where('pic_user_id', $this->staf1->id)->sole();
    expect($t->judul)->toBe('Verifikasi berkas masuk')->and($t->pemberi_jabatan_id)->toBe($this->jKetua->id)
        ->and(Tugas::where('pic_jabatan_id', $this->jKabid->id)->whereNull('pic_user_id')->sole()->pemberi_jabatan_id)->toBe($this->jKadis->id);

    // Staf melihatnya di Tupoksi Saya
    ($this->masuk)($this->staf1);
    Livewire::test('pages::brief.tupoksi')->assertSee('Verifikasi berkas masuk')->assertSee('Rekap mingguan')->assertDontSee('Pantau capaian tim');
});

test('butir nonaktif dan terhapus tidak terbit, riwayat tugas tetap utuh', function () {
    $b = ButirTugasRutin::create(['pic_jabatan_id' => $this->jStaf->id, 'uraian' => 'Verifikasi berkas', 'output' => 'Berkas']);
    $lama = ButirTugasRutin::create(['pic_jabatan_id' => $this->jStaf->id, 'uraian' => 'Dari formulir lama', 'output' => 'x', 'status' => 'nonaktif']);
    $lama2 = ButirTugasRutin::create(['pic_jabatan_id' => $this->jStaf->id, 'uraian' => 'Dari formulir lama 2', 'output' => 'x', 'status' => 'nonaktif']);
    $lain = ButirTugasRutin::create(['pic_jabatan_id' => $this->jKetua->id, 'uraian' => 'Milik jabatan lain', 'output' => 'x']);
    expect(($this->terbit)())->toBe(3); // 2 staf + Ketua Tim

    ($this->masuk)($this->admin);
    $c = Livewire::withQueryParams(['jabatan' => $this->jStaf->id])->test('pages::admin.tupoksi')->assertSet('sheet', true)->assertSee('2 butir belum berlaku');
    $c->call('aktifkanSemua')->call('ubahStatus', $b->id)->call('hapus', $lama2->id);
    expect($b->fresh()->status)->toBe('nonaktif')->and($lama->fresh()->status)->toBe('aktif')->and($lama2->fresh()->status)->toBe('arsip')
        ->and(Tugas::where('butir_rutin_id', $b->id)->count())->toBe(2);

    // Butir jabatan lain tidak bisa diubah lewat panel jabatan ini
    Livewire::withQueryParams(['jabatan' => $this->jStaf->id])->test('pages::admin.tupoksi')->call('hapus', $lain->id)->assertStatus(404);
    expect($lain->fresh()->status)->toBe('aktif');

    $this->travel(1)->days();
    ($this->terbit)();
    expect(Tugas::where('pic_jabatan_id', $this->jStaf->id)->where('tanggal', today()->toDateString())->distinct()->pluck('judul')->all())->toBe(['Dari formulir lama']);

    // Mengubah butir tidak mengubah tugas yang sudah terbit
    $c->call('ubah', $lama->id)->assertSet('form.uraian', 'Dari formulir lama')->set('form.uraian', 'Uraian baru')->call('simpan')->assertHasNoErrors();
    expect($lama->fresh()->uraian)->toBe('Uraian baru')->and(Tugas::where('butir_rutin_id', $lama->id)->value('judul'))->toBe('Dari formulir lama');
});

test('pencarian dan filter tupoksi, serta fungsi unit untuk bawahan', function () {
    ButirTugasRutin::create(['pic_jabatan_id' => $this->jStaf->id, 'uraian' => 'Verifikasi berkas', 'output' => 'Berkas']);
    ($this->masuk)($this->admin);
    $nama = fn ($c) => $c->instance()->list->flatten(1)->pluck('nama')->all();
    $c = Livewire::test('pages::admin.tupoksi');
    expect($nama($c->set('cari', 'staf dua')))->toBe(['Analis Perizinan'])
        ->and($nama($c->set('cari', 'verifikasi')))->toBe(['Analis Perizinan'])
        ->and($nama($c->set('cari', '')->set('tampil', 'kosong')))->toBe(['Kepala Bidang Pelayanan', 'Ketua Tim Perizinan'])
        ->and($nama($c->set('tampil', '')->set('jenjang', 'jf_muda')))->toBe(['Ketua Tim Perizinan']);

    $c->call('buka', $this->jKetua->id)->set('fungsi', 'Menyelenggarakan layanan perizinan.')->call('simpanFungsi')->assertHasNoErrors();
    ($this->masuk)($this->staf1);
    Livewire::test('pages::brief.tupoksi')->assertSee('Menyelenggarakan layanan perizinan.');
});

test('pejabat tidak lagi punya formulir setup dan tidak bisa mengatur tupoksi', function () {
    foreach ([$this->kabid, $this->ketua] as $u) {
        ($this->masuk)($u);
        $rute = collect(Menu::grup())->pluck('items')->flatten(1)->pluck('route');
        expect($rute)->not->toContain('setup')->not->toContain('admin.tupoksi');
        $this->get('/admin/tupoksi')->assertForbidden();
        $this->get('/setup')->assertRedirect('/beranda');
        $this->get('/setup/progres')->assertRedirect('/beranda');
    }
    ($this->masuk)($this->admin);
    expect(collect(Menu::grup())->pluck('items')->flatten(1)->pluck('route'))->toContain('admin.tupoksi');
});
