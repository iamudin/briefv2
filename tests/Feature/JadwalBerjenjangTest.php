<?php

use App\Enums\Role;
use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\Unit;
use App\Models\User;
use App\Services\ArahanService;
use App\Services\EvaluasiService;
use App\Services\ProsesService;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Jam;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Revisi jadwal berjenjang (2026-12-15):
 *  - Kadis → Eselon III manual atau otomatis (07.20 bila Kadis belum mengirim arahan);
 *  - Eselon III (≤ 07.45) dan Eselon IV (≤ 08.15) wajib memberi tugas minimal arahan; lewat batas → arahan atasan
 *    diteruskan otomatis dan tidak tepat waktu; bila bebas tugas → langsung diteruskan dan tidak dinilai;
 *  - batas laporan staf 15.00, Eselon IV 15.30, Eselon III 16.00; pengingat 15 menit sebelum tenggat tiap tugas,
 *    dirangkum satu notifikasi per orang per tenggat.
 */
beforeEach(function () {
    BebasTugas::lupakanCache(); // cache per tanggal bersifat statis; tes sebelumnya memakai tanggal yang sama
    $this->senin = Date::parse('next monday');
    $this->travelTo($this->senin->setTime(7, 0));
    $unit = Unit::create(['nama' => 'Bidang Pelayanan', 'jenis' => 'bidang']);
    $j = fn (string $nama, string $jenjang, ?Jabatan $atasan) => Jabatan::create(['nama' => $nama, 'jenjang' => $jenjang, 'unit_id' => $unit->id, 'atasan_id' => $atasan?->id]);
    $this->jKadis = $j('Kepala Dinas', 'kadis', null);
    $this->jKabid = $j('Kepala Bidang Pelayanan', 'eselon3', $this->jKadis);
    $this->jKetua = $j('Ketua Tim Perizinan', 'jf_muda', $this->jKabid);
    $this->jStaf = $j('Analis Perizinan', 'staf', $this->jKetua);
    $this->jStafKabid = $j('Pengelola Data Bidang', 'staf', $this->jKabid);
    $u = fn (string $nama, Jabatan $jab) => User::factory()->create(['name' => $nama, 'jabatan_id' => $jab->id]);
    $this->kadis = $u('Kadis Uji', $this->jKadis);
    $this->kabid = $u('Kabid Uji', $this->jKabid);
    $this->ketua = $u('Ketua Uji', $this->jKetua);
    $this->staf1 = $u('Staf Satu', $this->jStaf);
    $this->staf2 = $u('Staf Dua', $this->jStaf);
    $this->stafKabid = $u('Staf Kabid', $this->jStafKabid);

    $this->masuk = function (User $u) {
        Akses::reset();
        BebasTugas::lupakanCache();
        session()->forget('jabatan_aktif');
        $this->actingAs($u);
    };
    $this->bebas = function (User $u, Jabatan $atasan) {
        BebasTugas::create(['user_id' => $u->id, 'jabatan_id' => $u->jabatan_id, 'atasan_jabatan_id' => $atasan->id, 'jenis' => 'cuti',
            'mulai' => today(), 'sampai' => today(), 'keterangan' => 'Cuti.', 'bukti_path' => 'x', 'bukti_nama' => 'x', 'status' => 'disetujui']);
        BebasTugas::lupakanCache();
    };
    $this->jam = fn (int $h, int $m) => $this->travelTo($this->senin->setTime($h, $m));
    $this->proses = fn (string $p) => app(ProsesService::class)->jalankan($p);
});

test('jam baru dan jadwal proses mengikuti Jam & Target', function () {
    expect(collect(['buka_siap', 'batas_kadis', 'batas_eselon3', 'batas_siap', 'batas_eselon4', 'batas_laporan', 'batas_laporan_eselon4', 'batas_laporan_eselon3', 'batas_verifikasi'])
        ->mapWithKeys(fn ($k) => [$k => Pengaturan::get('jam.'.$k)])->all())->toBe([
            'buka_siap' => '07.20', 'batas_kadis' => '07.20', 'batas_eselon3' => '07.45', 'batas_siap' => '08.00', 'batas_eselon4' => '08.15',
            'batas_laporan' => '15.00', 'batas_laporan_eselon4' => '15.30', 'batas_laporan_eselon3' => '16.00', 'batas_verifikasi' => '16.30',
        ]);
    $jadwal = collect(ProsesService::daftar())->map(fn ($p) => ProsesService::jamJadwal($p[1]));
    expect($jadwal->only(['arahan_kadis', 'pengingat_eselon3', 'arahan_eselon3', 'pengingat_eselon4', 'arahan_eselon4', 'pengingat_laporan', 'pengingat_tenggat'])->all())
        ->toBe(['arahan_kadis' => '07.20', 'pengingat_eselon3' => '07.30', 'arahan_eselon3' => '07.45', 'pengingat_eselon4' => '08.00', 'arahan_eselon4' => '08.15',
            'pengingat_tenggat' => null, 'pengingat_laporan' => '14.45']); // per tenggat: dicek tiap menit

    // Batas laporan per jenjang
    expect(Jam::batasLaporan($this->jStaf)->format('H.i'))->toBe('15.00')
        ->and(Jam::batasLaporan($this->jKetua)->format('H.i'))->toBe('15.30')
        ->and(Jam::batasLaporan($this->jKabid)->format('H.i'))->toBe('16.00');

    // Teks arahan otomatis dapat diubah admin di Jam & Target
    $admin = User::factory()->create(['role' => Role::Admin]);
    ($this->masuk)($admin);
    Livewire::test('pages::admin.pengaturan')->assertSee('Arahan otomatis')
        ->set('nilai.teks__arahan_otomatis', 'x')->call('simpan')->assertHasErrors('nilai.teks__arahan_otomatis')
        ->set('nilai.teks__arahan_otomatis', 'Laksanakan tupoksi dan laporkan sebelum batas.')->call('simpan')->assertHasNoErrors();
    expect(Pengaturan::get('teks.arahan_otomatis'))->toBe('Laksanakan tupoksi dan laporkan sebelum batas.');
});

test('Kadis lupa: arahan umum otomatis 07.20; Eselon III / IV yang tidak memberi tugas diteruskan otomatis dan tidak tepat waktu', function () {
    // 07.20: Kadis belum mengirim -> arahan umum otomatis (sah, tidak terlambat), Kabid diberi tahu
    ($this->jam)(7, 20);
    ($this->proses)('arahan_kadis');
    $kadis = Arahan::where('pengirim_jabatan_id', $this->jKadis->id)->sole();
    expect($kadis)->otomatis->toBeTrue()->terlambat->toBeFalse()->pengirim_user_id->toBeNull()
        ->and($kadis->isi)->toBe(Pengaturan::get('teks.arahan_otomatis'))
        ->and(Notifikasi::where('jabatan_id', $this->jKabid->id)->where('jenis', 'arahan')->value('judul'))->toBe('Arahan umum hari ini');
    ($this->proses)('arahan_kadis'); // tidak dobel
    expect(Arahan::where('pengirim_jabatan_id', $this->jKadis->id)->count())->toBe(1);

    // Kadis masih dapat memperbaruinya
    ($this->masuk)($this->kadis);
    Livewire::test('pages::brief.arahan-kadis')->assertSee('Otomatis 07.20')->set('umum', 'Fokus: berkas lewat SLA tuntas hari ini.')->call('kirim')->assertHasNoErrors();
    expect($kadis->fresh()->isi)->toBe('Fokus: berkas lewat SLA tuntas hari ini.');

    // 07.45: Kabid tidak memberi tugas -> arahan Kadis diteruskan otomatis ke Ketua Tim & staf langsungnya; tercatat tidak tepat waktu
    ($this->jam)(7, 45);
    ($this->proses)('arahan_eselon3');
    $kabid = Arahan::where('pengirim_jabatan_id', $this->jKabid->id)->sole();
    expect($kabid)->otomatis->toBeTrue()->terlambat->toBeTrue()->induk_id->toBe($kadis->id)
        ->and($kabid->isi)->toBe('Fokus: berkas lewat SLA tuntas hari ini.')
        ->and(Notifikasi::where('user_id', $this->stafKabid->id)->where('jenis', 'arahan')->exists())->toBeTrue()
        ->and(Notifikasi::where('jabatan_id', $this->jKetua->id)->where('jenis', 'arahan')->value('judul'))->toBe('Arahan diteruskan otomatis dari Kepala Bidang Pelayanan');

    // Ketua Tim memberi tugas sendiri sebelum 08.15 -> tidak diteruskan otomatis, tepat waktu
    ($this->jam)(8, 5);
    ($this->masuk)($this->ketua);
    Livewire::test('pages::brief.bagi-tugas')->assertSee('Wajib dikirim 07.20–08.15')
        ->set('arahanTim', 'Kerjakan berkas loket.')->call('bagikan')->assertHasNoErrors();
    ($this->jam)(8, 15);
    ($this->proses)('arahan_eselon4');
    expect(Arahan::where('pengirim_jabatan_id', $this->jKetua->id)->sole())->otomatis->toBeFalse()->terlambat->toBeFalse();

    // Arahan berjenjang tepat waktu: Ketua Tim saja (1 dari 2); Kepatuhan menandai Kabid
    expect(app(EvaluasiService::class)->arahanTepat(today(), today()))->toBe([1, 2]);
    ($this->masuk)($this->kadis);
    Livewire::test('pages::brief.kepatuhan')->assertSee('arahan atasan diteruskan otomatis 07.45 · tidak tepat waktu');
    ($this->masuk)($this->kabid);
    Livewire::test('pages::brief.bagi-tugas')->assertSee('Diteruskan otomatis 07.45 · tidak tepat waktu');
});

test('pejabat bebas tugas: arahan atasan langsung diteruskan ke bawahannya dan tidak dinilai', function () {
    ($this->bebas)($this->ketua, $this->jKabid);

    // Kabid mengirim arahan 07.30 -> Ketua Tim (cuti, tanpa Plh) langsung meneruskannya ke staf
    ($this->jam)(7, 30);
    app(ArahanService::class)->kirim($this->jKabid, $this->kabid, 'Tuntaskan berkas lewat SLA.');
    $ketua = Arahan::where('pengirim_jabatan_id', $this->jKetua->id)->sole();
    expect($ketua)->otomatis->toBeTrue()->terlambat->toBeFalse()->isi->toBe('Tuntaskan berkas lewat SLA.')
        ->and(Notifikasi::whereIn('user_id', [$this->staf1->id, $this->staf2->id])->where('jenis', 'arahan')->count())->toBe(2);

    // Tidak diingatkan dan tidak diteruskan dua kali; tidak dihitung di arahan berjenjang
    ($this->jam)(8, 0);
    ($this->proses)('pengingat_eselon4');
    ($this->jam)(8, 15);
    ($this->proses)('arahan_eselon4');
    expect(Notifikasi::where('jenis', 'pengingat_bagi')->exists())->toBeFalse()
        ->and(Arahan::where('pengirim_jabatan_id', $this->jKetua->id)->count())->toBe(1)
        ->and(app(EvaluasiService::class)->arahanTepat(today(), today()))->toBe([1, 1]);

    // Penerima bebas tugas tidak dapat diberi tugas, juga lewat layanan
    ($this->bebas)($this->staf1, $this->jKetua);
    expect(fn () => app(TugasService::class)->beriTugas(['judul' => 'Rekap'], $this->jKabid, $this->kabid, null, $this->jKetua))->toThrow(HttpException::class)
        ->and(fn () => app(TugasService::class)->beriTugas(['judul' => 'Rekap'], $this->jKetua, $this->kabid, $this->staf1))->toThrow(HttpException::class);
    $t = app(TugasService::class)->beriTugas(['judul' => 'Rekap'], $this->jKabid, $this->kabid, $this->stafKabid);
    expect($t->tenggat)->toBe('15.00'); // tenggat bawaan = batas laporan jenjang penerima
});

test('pengingat laporan 15 menit sebelum tenggat, dirangkum per orang per tenggat; tidak melapor dinilai per jenjang', function () {
    foreach ([$this->kabid, $this->ketua, $this->staf1, $this->staf2, $this->stafKabid] as $u) {
        Siap::create(['user_id' => $u->id, 'jabatan_id' => $u->jabatan_id, 'tanggal' => today(), 'waktu' => $this->senin->setTime(7, 30)]);
    }
    $svc = app(TugasService::class);
    ($this->jam)(9, 0);
    // Staf 1: tugas A–D bertenggat 15.00 (bawaan batas laporan staf) + tugas khusus E bertenggat 14.00
    $abcd = collect(['A', 'B', 'C', 'D'])->map(fn ($h) => $svc->beriTugas(['judul' => 'Tugas '.$h], $this->jKetua, $this->ketua, $this->staf1));
    $e = $svc->beriTugas(['judul' => 'Tugas khusus E', 'tenggat' => '14.00'], $this->jKetua, $this->ketua, $this->staf1);
    $tStaf2 = $svc->beriTugas(['judul' => 'Tugas staf dua'], $this->jKetua, $this->ketua, $this->staf2);
    $tKetua = $svc->beriTugas(['judul' => 'Tugas ketua'], $this->jKabid, $this->kabid, null, $this->jKetua);
    $tKabid = $svc->beriTugas(['judul' => 'Tugas kabid'], $this->jKadis, $this->kadis, null, $this->jKabid);
    expect($abcd->pluck('tenggat')->unique()->all())->toBe(['15.00'])
        ->and($tKetua->tenggat)->toBe('15.30')->and($tKabid->tenggat)->toBe('16.00');
    $svc->alihkan($tKabid, $this->ketua->jabatan, $this->jKabid, $this->kabid); // Kabid meneruskan = mengerjakan
    $svc->lapor($tStaf2, $this->staf2, $this->jStaf, ['status_hasil' => 'sebagian', 'hasil' => 'Separuh berkas selesai.']);
    $pengingat = fn () => Notifikasi::where('jenis', 'pengingat_laporan')->orderBy('id')->get();

    // 13.44 belum; 13.45 satu pengingat untuk tugas khusus E (tenggat 14.00)
    ($this->jam)(13, 44);
    ($this->proses)('pengingat_tenggat');
    expect($pengingat())->toHaveCount(0);
    ($this->jam)(13, 45);
    ($this->proses)('pengingat_tenggat');
    ($this->jam)(13, 46);
    ($this->proses)('pengingat_tenggat'); // tidak dobel
    expect($pengingat())->toHaveCount(1)
        ->and($pengingat()->first())->user_id->toBe($this->staf1->id)->judul->toBe('Segera laporkan tugas · tenggat 14.00')
        ->and($pengingat()->first()->isi)->toContain('1 tugas bertenggat 14.00')->toContain('Tugas khusus E')->not->toContain('Tugas A');

    // 14.45: tugas A–D dirangkum dalam SATU notifikasi untuk staf 1; staf 2 sudah melapor
    ($this->jam)(14, 45);
    ($this->proses)('pengingat_tenggat');
    $n = $pengingat()->where('user_id', $this->staf1->id)->last();
    expect($pengingat())->toHaveCount(2)
        ->and($n->isi)->toContain('4 tugas bertenggat 15.00 belum dilaporkan: Tugas A; Tugas B; Tugas C; Tugas D')->toContain('tuntas, sebagian, atau ada kendala')
        ->and($pengingat()->where('user_id', $this->staf2->id))->toBeEmpty()
        ->and($e->fresh()->pengingat_lapor_at)->not->toBeNull();

    // Staf tanpa tugas yang belum melapor sama sekali diingatkan pada batas laporan staf - 15 menit
    ($this->proses)('pengingat_laporan');
    expect($pengingat()->where('user_id', $this->stafKabid->id)->first()?->isi)->toContain('belum mengirim laporan hari ini');

    // 15.15: Ketua Tim (dua tugas bertenggat 15.30: dari Kabid & turunan tugas Kabid) -> satu pengingat ke jabatannya
    ($this->jam)(15, 15);
    ($this->proses)('pengingat_tenggat');
    $ketua = $pengingat()->where('jabatan_id', $this->jKetua->id);
    expect($ketua)->toHaveCount(1)->and($ketua->first()->isi)->toContain('bertenggat 15.30');

    // 15.20: staf1 sudah "tidak melapor"; Ketua Tim belum (batasnya 15.30)
    ($this->jam)(15, 20);
    $rows = app(EvaluasiService::class)->hitungRekap(today())->keyBy('user_id');
    expect($rows[$this->staf1->id]['kategori'])->toBe('lapor')
        ->and($rows[$this->staf2->id]['kategori'])->toBeNull()
        ->and($rows[$this->ketua->id]['kategori'])->toBeNull();

    // 15.45: Kabid sudah meneruskan tugasnya -> tidak diingatkan
    ($this->jam)(15, 45);
    ($this->proses)('pengingat_tenggat');
    expect($pengingat()->where('jabatan_id', $this->jKabid->id))->toBeEmpty();

    // 16.10: Ketua Tim lewat batas tanpa melapor / meneruskan -> tidak patuh; Kabid patuh
    ($this->jam)(16, 10);
    $rows = app(EvaluasiService::class)->hitungRekap(today())->keyBy('user_id');
    expect($rows[$this->ketua->id]['kategori'])->toBe('lapor')->and($rows[$this->kabid->id]['kategori'])->toBeNull();
    expect(Laporan::count())->toBe(1);
});
