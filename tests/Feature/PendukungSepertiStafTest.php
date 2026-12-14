<?php

use App\Enums\Role;
use App\Models\ButirTugasRutin;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\Unit;
use App\Models\User;
use App\Services\EvaluasiService;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Menu;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** Tim pendukung (satpam, CS, pengemudi) bekerja sama seperti staf; fitur checklist sudah dihapus. */
beforeEach(function () {
    $this->travelTo(Date::parse('next monday 08:00'));
    $unit = Unit::create(['nama' => 'Subbagian Umum', 'jenis' => 'subbagian']);
    $j = fn (string $nama, string $jenjang, ?Jabatan $atasan) => Jabatan::create(['nama' => $nama, 'jenjang' => $jenjang, 'unit_id' => $unit->id, 'atasan_id' => $atasan?->id]);
    $this->jKadis = $j('Kepala Dinas', 'kadis', null);
    $this->jSek = $j('Sekretaris', 'eselon3', $this->jKadis);
    $this->jKasubbag = $j('Kasubbag Umum', 'eselon4', $this->jSek);
    $this->jSatpam = $j('Satpam', 'pendukung', $this->jKasubbag);
    $this->jStaf = $j('Pelaksana Umum', 'staf', $this->jKasubbag);
    $u = fn (string $nama, Jabatan $jab) => User::factory()->create(['name' => $nama, 'jabatan_id' => $jab->id]);
    $this->kasubbag = $u('Kasubbag Uji', $this->jKasubbag);
    $this->satpam = $u('Satpam Uji', $this->jSatpam);
    $this->staf = $u('Staf Uji', $this->jStaf);
    $this->masuk = function (User $u) {
        Akses::reset();
        session()->forget('jabatan_aktif');
        $this->actingAs($u);
    };
});

test('menu dan beranda tim pendukung sama dengan staf, checklist sudah tidak ada', function () {
    $rute = function (User $u) {
        ($this->masuk)($u);

        return [collect(Menu::grup())->pluck('items')->flatten(1)->pluck('route')->all(), collect(Menu::mobile())->pluck('route')->all()];
    };
    expect($rute($this->satpam))->toBe($rute($this->staf));

    ($this->masuk)($this->satpam);
    $this->get('/beranda')->assertRedirect(route('hari-ini'));
    $this->get('/checklist')->assertRedirect('/hari-ini'); // tautan lama

    ($this->masuk)(User::factory()->create(['role' => Role::Admin]));
    expect(collect(Menu::grup())->pluck('items')->flatten(1)->pluck('label'))->not->toContain('Checklist Pendukung');
    $this->get('/admin/checklist')->assertRedirect('/admin/tupoksi');
});

test('satpam menerima tupoksi, SIAP setelah tugas atasan, melapor, diverifikasi, dan dinilai seperti staf', function () {
    foreach ([$this->jSatpam, $this->jStaf] as $jab) {
        ButirTugasRutin::create(['pic_jabatan_id' => $jab->id, 'uraian' => 'Patroli keliling gedung', 'output' => 'Catatan', 'tenggat' => '11.00']);
    }
    $svc = app(TugasService::class);
    expect($svc->terbitkanRutin(now()))->toBe(2);
    $rutin = Tugas::where('pic_user_id', $this->satpam->id)->sole();

    // SIAP menunggu tugas pertama dari atasan, sama seperti staf
    ($this->masuk)($this->satpam);
    Livewire::test('pages::brief.hari-ini')->assertSee('Patroli keliling gedung')->assertSeeHtml('data-siap-menunggu');
    foreach ([$this->satpam, $this->staf] as $u) {
        $svc->beriTugas(['judul' => 'Atur parkir tamu'], $this->jKasubbag, $this->kasubbag, $u);
    }
    Livewire::test('pages::brief.hari-ini')->assertDontSeeHtml('data-siap-menunggu')->call('konfirmasiSiap', 1.47, 102.11, 10);
    expect(Siap::where('user_id', $this->satpam->id)->exists())->toBeTrue();

    // Lapor -> diverifikasi atasan langsung
    Livewire::test('pages::brief.lapor', ['tugas' => $rutin])->set('hasil', 'Patroli selesai, kondisi aman.')->call('kirim')->assertHasNoErrors();
    $lap = Laporan::where('tugas_id', $rutin->id)->sole();
    expect($lap->verifikasi)->toBe('menunggu')->and($lap->tujuan_jabatan_id)->toBe($this->jKasubbag->id);
    ($this->masuk)($this->kasubbag);
    Livewire::test('pages::brief.verifikasi')->assertSee('Patroli selesai, kondisi aman.')->call('putuskan', $lap->id, 'diterima');
    expect($rutin->fresh()->status)->toBe('tuntas');

    // Penilaian: staf dengan kerja yang sama mendapat skor yang sama (tanpa poin bukti otomatis)
    $tStaf = Tugas::where('pic_user_id', $this->staf->id)->where('sumber', 'rutin')->sole();
    ($this->masuk)($this->staf);
    Livewire::test('pages::brief.hari-ini')->call('konfirmasiSiap', 1.47, 102.11, 10);
    $svc->lapor($tStaf, $this->staf, $this->jStaf, ['status_hasil' => 'tuntas', 'hasil' => 'Selesai.']);
    $rows = app(EvaluasiService::class)->hitungRekap(today())->keyBy('user_id');
    expect($rows[$this->satpam->id]['laporan'])->toBe(1)->and($rows[$this->satpam->id]['skor'])->toBe($rows[$this->staf->id]['skor']);
});

test('migrasi memindahkan butir checklist menjadi tupoksi harian', function () {
    $item = fn (string $u, string $b, bool $a, int $n) => ['jabatan_id' => $this->jSatpam->id, 'uraian' => $u, 'batas' => $b, 'aktif' => $a, 'urutan' => $n];
    DB::table('checklist_items')->insert([$item('Cek pintu layanan', '07.30', true, 0), $item('Patroli gedung', '11.00', true, 1), $item('Butir lama', '12.00', false, 2)]);
    ButirTugasRutin::create(['pic_jabatan_id' => $this->jSatpam->id, 'uraian' => 'Patroli gedung', 'output' => 'Catatan']); // sudah diisi admin

    $m = require database_path('migrations/2026_12_10_000002_checklist_pendukung_ke_tupoksi.php');
    $m->up();
    $m->up(); // aman bila dijalankan ulang
    $b = $this->jSatpam->tupoksi()->get()->keyBy('uraian');
    expect($b)->toHaveCount(3)
        ->and($b['Cek pintu layanan']->tenggat)->toBe('07.30')->and($b['Cek pintu layanan']->frekuensi)->toBe('harian')->and($b['Cek pintu layanan']->status)->toBe('aktif')
        ->and($b['Butir lama']->status)->toBe('nonaktif')
        ->and($b['Patroli gedung']->output)->toBe('Catatan');
});
