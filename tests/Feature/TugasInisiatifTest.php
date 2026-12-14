<?php

use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\RekapHarian;
use App\Models\Tugas;
use App\Models\Unit;
use App\Models\User;
use App\Services\ProsesService;
use App\Services\TugasService;
use App\Support\Akses;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Tugas inisiatif: langsung aktif tanpa persetujuan atasan, dan hanya berlaku pada hari dibuat. */
beforeEach(function () {
    $this->senin = Date::parse('next monday 09:00');
    $this->travelTo($this->senin);
    $unit = Unit::create(['nama' => 'Bidang Pelayanan', 'jenis' => 'bidang']);
    $j = fn (string $nama, string $jenjang, ?Jabatan $atasan) => Jabatan::create(['nama' => $nama, 'jenjang' => $jenjang, 'unit_id' => $unit->id, 'atasan_id' => $atasan?->id]);
    $this->jKadis = $j('Kepala Dinas', 'kadis', null);
    $this->jKabid = $j('Kepala Bidang Pelayanan', 'eselon3', $this->jKadis);
    $this->jKetua = $j('Ketua Tim Perizinan', 'jf_muda', $this->jKabid);
    $this->jStaf = $j('Analis Perizinan', 'staf', $this->jKetua);
    $u = fn (string $nama, Jabatan $jab) => User::factory()->create(['name' => $nama, 'jabatan_id' => $jab->id]);
    $this->ketua = $u('Ketua Uji', $this->jKetua);
    $this->staf = $u('Staf Uji', $this->jStaf);
    $this->masuk = function (User $u) {
        Akses::reset();
        session()->forget('jabatan_aktif');
        $this->actingAs($u);
    };
    $this->tambah = function (string $uraian = 'Susun daftar pertanyaan pemohon') {
        Livewire::test('pages::brief.tupoksi')->set('uraian', $uraian)->set('output', 'Dokumen FAQ')->call('tambahInisiatif')->assertHasNoErrors();

        return Tugas::where('judul', $uraian)->sole();
    };
});

test('inisiatif langsung masuk tugas hari ini, dilaporkan, lalu diverifikasi atasan', function () {
    ($this->masuk)($this->staf);
    $t = ($this->tambah)();
    expect($t->status)->toBe('baru')->and($t->tanggal->isToday())->toBeTrue()
        ->and(Notifikasi::where('jabatan_id', $this->jKetua->id)->exists())->toBeFalse(); // atasan tidak perlu memutuskan apa pun
    Livewire::test('pages::brief.hari-ini')->assertSee($t->judul)->assertDontSee('Menunggu persetujuan');

    Livewire::test('pages::brief.lapor', ['tugas' => $t])->set('hasil', 'Daftar 12 pertanyaan selesai.')->call('kirim')->assertHasNoErrors();
    $l = Laporan::where('tugas_id', $t->id)->sole();
    expect($l->verifikasi)->toBe('menunggu')->and($l->tujuan_jabatan_id)->toBe($this->jKetua->id);

    ($this->masuk)($this->ketua);
    Livewire::test('pages::brief.verifikasi')->assertDontSee('Usulan tugas inisiatif')->assertSee('Daftar 12 pertanyaan selesai.')->call('putuskan', $l->id, 'diterima');
    expect($t->fresh()->status)->toBe('tuntas');

    // Berlaku juga untuk pejabat: melekat pada jabatannya
    $tk = ($this->tambah)('Rapikan alur antrean layanan');
    expect($tk->pic_jabatan_id)->toBe($this->jKetua->id)->and($tk->pic_user_id)->toBeNull();
});

test('inisiatif tidak bisa dilaporkan di hari lain dan tidak terbawa ke besok', function () {
    ($this->masuk)($this->staf);
    $t = ($this->tambah)();
    $atasan = app(TugasService::class)->beriTugas(['judul' => 'Tugas dari atasan'], $this->jKetua, $this->ketua, $this->staf);

    // Halaman masih terbuka saat hari berganti (proses tutup hari belum jalan)
    $terbuka = Livewire::test('pages::brief.lapor', ['tugas' => $t])->set('hasil', 'Terlambat melapor.');
    $this->travelTo($this->senin->addDay()->setTime(8, 0));
    $terbuka->call('kirim');
    expect(Laporan::where('tugas_id', $t->id)->exists())->toBeFalse()
        ->and(fn () => app(TugasService::class)->lapor($t->fresh(), $this->staf, $this->jStaf, ['status_hasil' => 'tuntas', 'hasil' => 'x']))->toThrow(HttpException::class);
    Livewire::test('pages::brief.lapor', ['tugas' => $t->fresh()])->assertSeeHtml('data-inisiatif-lewat')->assertDontSee('Kirim Laporan');

    // Tutup hari: inisiatif yang tak dilaporkan ditutup & tidak dinilai; tugas dari atasan tetap terbawa
    $this->travelTo($this->senin->setTime(23, 0));
    expect(app(ProsesService::class)->tutupHari())->toContain('1 tugas terbawa')->toContain('1 inisiatif');
    expect($t->fresh()->status)->toBe('batal')->and(Tugas::where('judul', $t->judul)->count())->toBe(1)
        ->and(Tugas::where('judul', 'Tugas dari atasan')->whereNotNull('dibawa_dari')->count())->toBe(1);
    $rekap = RekapHarian::where('user_id', $this->staf->id)->where('tanggal', $this->senin->toDateString())->sole();
    expect($rekap->tugas_total)->toBe(1)->and($rekap->inisiatif)->toBe(0);

    $this->travelTo($this->senin->addDay()->setTime(8, 0));
    Livewire::test('pages::brief.tupoksi')->assertSee('Tidak dilaporkan');
    Livewire::test('pages::brief.lapor')->assertDontSee($t->judul);
});

test('inisiatif yang dilaporkan di harinya tetap bisa direvisi dan diverifikasi setelahnya', function () {
    ($this->masuk)($this->staf);
    $t = ($this->tambah)();
    $l = app(TugasService::class)->lapor($t, $this->staf, $this->jStaf, ['status_hasil' => 'tuntas', 'hasil' => 'Selesai.']);
    $this->travelTo($this->senin->setTime(23, 0));
    app(ProsesService::class)->tutupHari();
    expect($t->fresh()->status)->toBe('dilaporkan');

    $this->travelTo($this->senin->addDay()->setTime(9, 0));
    Livewire::test('pages::brief.lapor', ['tugas' => $t->fresh()])->assertSee('Laporan Anda')->assertSeeHtml('data-revisi');
    ($this->masuk)($this->ketua);
    Livewire::test('pages::brief.verifikasi')->assertSee('tidak dapat dilaporkan ulang')->call('putuskan', $l->id, 'diterima');
    expect($t->fresh()->status)->toBe('tuntas');
});

test('migrasi: usulan yang masih menunggu diaktifkan bila hari ini, ditutup bila sudah lewat', function () {
    $buat = fn (string $judul, $tgl, string $s) => Tugas::create(['judul' => $judul, 'tanggal' => $tgl, 'sumber' => 'inisiatif', 'status' => 'baru', 'status_inisiatif' => $s,
        'pic_user_id' => $this->staf->id, 'pic_jabatan_id' => $this->jStaf->id]);
    $ini = $buat('Hari ini', today(), 'menunggu');
    $lalu = $buat('Minggu lalu', today()->subDays(7), 'menunggu');
    $ok = $buat('Dulu disetujui', today()->subDays(7), 'disetujui');
    (require database_path('migrations/2026_12_10_000003_inisiatif_tanpa_persetujuan.php'))->up();
    expect(Tugas::aktif()->pluck('id')->all())->toBe([$ini->id, $ok->id])
        ->and($lalu->fresh()->status)->toBe('batal')->and($ok->fresh()->status_inisiatif)->toBe('disetujui');
});
