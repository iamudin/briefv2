<?php

use App\Models\Arahan;
use App\Models\BebasTugas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\PesanLangsung;
use App\Models\RekapHarian;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\Unit;
use App\Models\User;
use App\Models\WhatsappPesan;
use App\Services\ArahanService;
use App\Services\BebasTugasService;
use App\Services\EvaluasiService;
use App\Services\ProsesService;
use App\Services\TugasService;
use App\Services\WhatsAppService;
use App\Support\Akses;
use App\Support\Menu;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Revisi alur berjenjang:
 *  1. SIAP muncul sesuai jadwal untuk semua bawahan (revisi 2026-12-15; sebelumnya menunggu tugas pertama);
 *  2. lampiran tugas khusus saat bagi tugas;
 *  3. Eselon III memakai Bagi Tugas & Verifikasi seperti Eselon IV (Arahan Bidang dihapus);
 *  4. Bebas Tugas (cuti / izin / sakit) → tidak menerima instruksi & tidak dinilai.
 */
beforeEach(function () {
    Storage::fake('local');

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
});

function masukSebagai(User $u): User
{
    Akses::reset();
    BebasTugas::lupakanCache();
    session()->forget('jabatan_aktif');
    test()->actingAs($u);

    return $u;
}

test('tombol SIAP muncul sesuai jadwal untuk semua bawahan tanpa menunggu tugas dari atasan', function () {
    // Revisi 2026-12-15: SIAP dibuka jam buka SIAP (07.20) s.d. batas SIAP (08.00) untuk staf maupun eselon.
    // (Tanpa unggahan berkas: perjalanan waktu mengganggu berkas sementara Livewire.)
    $senin = Date::parse('next monday');
    $this->travelTo($senin->setTime(7, 10));

    // Sebelum 07.20: tombol belum muncul, SIAP ditolak
    masukSebagai($this->staf1);
    Livewire::test('pages::brief.hari-ini')->assertSeeHtml('data-siap-menunggu')->assertSee('Tombol SIAP muncul pukul 07.20')
        ->call('konfirmasiSiap', 1.47, 102.11, 10);
    expect(Siap::where('user_id', $this->staf1->id)->exists())->toBeFalse();

    // 07.25: muncul untuk staf tanpa tugas apa pun, juga untuk Eselon IV dan Eselon III
    $this->travelTo($senin->setTime(7, 25));
    expect(Tugas::count())->toBe(0);
    Livewire::test('pages::brief.hari-ini')->assertDontSeeHtml('data-siap-menunggu')->assertSee('SIAP 07.20–08.00')->assertSee('batas laporan 15.00')
        ->call('konfirmasiSiap', 1.47, 102.11, 10);
    expect(Siap::where('user_id', $this->staf1->id)->first()->terlambat)->toBeFalse();
    foreach ([[$this->ketua, '15.30'], [$this->kabid, '16.00']] as [$pejabat, $batasLapor]) {
        masukSebagai($pejabat);
        Livewire::test('pages::brief.hari-ini')->assertDontSeeHtml('data-siap-menunggu')->assertSee('batas laporan '.$batasLapor)
            ->call('konfirmasiSiap', 1.47, 102.11, 10);
    }
    expect(Siap::whereIn('user_id', [$this->ketua->id, $this->kabid->id])->count())->toBe(2);

    // Lewat 08.00 tetap dapat SIAP, tercatat terlambat
    $this->travelTo($senin->setTime(8, 10));
    masukSebagai($this->staf2);
    Livewire::test('pages::brief.hari-ini')->call('konfirmasiSiap', 1.47, 102.11, 10);
    expect(Siap::where('user_id', $this->staf2->id)->first()->terlambat)->toBeTrue();

    // Rekap: SIAP wajib bagi semua yang bertugas; yang tidak SIAP sampai batas = tidak patuh (siap)
    $this->travelTo($senin->setTime(10, 0));
    $rows = app(EvaluasiService::class)->hitungRekap(today())->keyBy('user_id');
    expect($rows[$this->stafKabid->id]['siap_wajib'])->toBeTrue()
        ->and($rows[$this->stafKabid->id]['kategori'])->toBe('siap')
        ->and($rows[$this->staf1->id]['siap_tepat'])->toBeTrue()
        ->and($rows[$this->staf2->id]['siap_tepat'])->toBeFalse();
    $ind = app(EvaluasiService::class)->indikator(today(), today(), [$this->jStaf->id, $this->jStafKabid->id]);
    expect($ind['siap']['a'])->toBe(2)->and($ind['siap']['b'])->toBe(3);
});

test('Eselon IV dapat melampirkan berkas pada tugas khusus', function () {
    masukSebagai($this->ketua);
    $c = Livewire::test('pages::brief.bagi-tugas')
        ->set('arahanTim', 'Selesaikan berkas prioritas hari ini.')
        ->set('baris.0.judul', 'Susun surat balasan')
        ->set('baris.0.pic', 'u'.$this->staf1->id)
        ->set('lampiran.0', UploadedFile::fake()->create('virus.exe', 10))
        ->call('bagikan')->assertHasErrors('lampiran.0');

    $c->set('lampiran.0', UploadedFile::fake()->create('Format Surat.pdf', 120, 'application/pdf'))
        ->call('tambahBaris')
        ->set('baris.1.judul', 'Rekap data izin')
        ->set('baris.1.pic', 'u'.$this->staf2->id)
        ->call('bagikan')->assertHasNoErrors();

    $t = Tugas::where('judul', 'Susun surat balasan')->firstOrFail();
    expect($t->lampiran_nama)->toBe('Format Surat.pdf')
        ->and(Tugas::where('judul', 'Rekap data izin')->value('lampiran_path'))->toBeNull();
    Storage::disk('local')->assertExists($t->lampiran_path);

    // Hanya pihak terkait yang dapat membuka lampiran
    masukSebagai($this->staf1);
    $this->get(route('tugas.lampiran', $t))->assertOk();
    $this->get(route('lapor', $t))->assertOk()->assertSee('Lampiran dari atasan: Format Surat.pdf');
    masukSebagai($this->staf2);
    $this->get(route('tugas.lampiran', $t))->assertForbidden();
    masukSebagai($this->kabid); // atasan (lingkup pantau)
    $this->get(route('tugas.lampiran', $t))->assertOk();
});

test('Eselon III memakai Bagi Tugas dan Verifikasi seperti Eselon IV, tanpa Arahan Bidang', function () {
    masukSebagai($this->kabid);
    expect(Akses::boleh('bagi-tugas'))->toBeTrue()->and(Akses::boleh('verifikasi'))->toBeTrue()
        ->and(collect(Menu::grup())->pluck('items')->flatten(1)->pluck('route'))->toContain('tim.bagi', 'tim.verifikasi')->not->toContain('arahan.bidang');
    $this->get('/beranda')->assertRedirect(route('tim.bagi'));
    $this->get('/arahan/bidang')->assertRedirect('/tim/bagi-tugas');

    // Anggota Eselon III: jabatan Ketua Tim (melekat pada jabatan) + staf langsung
    $c = Livewire::test('pages::brief.bagi-tugas');
    expect($c->instance()->anggota->keys()->sort()->values()->all())->toBe(['j'.$this->jKetua->id, 'u'.$this->stafKabid->id]);
    $c->set('arahanTim', 'Fokus pada berkas yang mendekati SLA.')
        ->set('baris.0.judul', 'Telaah 3 berkas rekomendasi')
        ->set('baris.0.pic', 'j'.$this->jKetua->id)
        ->set('baris.0.tenggat', '13.00')
        ->call('bagikan')->assertHasNoErrors();
    $arahan = Arahan::where('pengirim_jabatan_id', $this->jKabid->id)->firstOrFail();
    expect($arahan->tingkat)->toBe('eselon3');
    $t = Tugas::where('judul', 'Telaah 3 berkas rekomendasi')->firstOrFail();
    expect($t->pic_jabatan_id)->toBe($this->jKetua->id)->and($t->pic_user_id)->toBeNull();

    // Laporan Eselon IV kini menunggu verifikasi Eselon III
    masukSebagai($this->ketua);
    $lap = app(TugasService::class)->lapor($t, $this->ketua, $this->jKetua, ['status_hasil' => 'tuntas', 'hasil' => '3 berkas ditelaah.']);
    expect($lap->verifikasi)->toBe('menunggu')->and($t->fresh()->status)->toBe('dilaporkan');

    masukSebagai($this->kabid);
    Livewire::test('pages::brief.verifikasi')->assertSee('Telaah 3 berkas rekomendasi')->assertSee('Ketua Uji')
        ->call('putuskan', $lap->id, 'diterima');
    expect($t->fresh()->status)->toBe('tuntas')
        ->and(Notifikasi::where('jabatan_id', $this->jKetua->id)->where('judul', 'Laporan diterima oleh Kepala Bidang Pelayanan')->exists())->toBeTrue();

    // Laporan Eselon III atas tugas dari Kadis diverifikasi Kadis
    $tk = app(TugasService::class)->beriTugas(['judul' => 'Dari Kadis'], $this->jKadis, $this->kadis, null, $this->jKabid);
    $lk = app(TugasService::class)->lapor($tk, $this->kabid, $this->jKabid, ['status_hasil' => 'tuntas', 'hasil' => 'Selesai.']);
    expect($lk->verifikasi)->toBe('menunggu')->and($lk->tujuan_jabatan_id)->toBe($this->jKadis->id)->and($tk->fresh()->status)->toBe('dilaporkan');

    // Tugas masuk Eselon III dapat diturunkan ke jabatan Ketua Tim
    $masuk = app(TugasService::class)->beriTugas(['judul' => 'Instruksi Kadis'], $this->jKadis, $this->kadis, null, $this->jKabid);
    Livewire::test('pages::brief.bagi-tugas')->set("alihKe.{$masuk->id}", 'j'.$this->jKetua->id)->call('alihkan', $masuk->id);
    expect($masuk->fresh()->status)->toBe('dialihkan')
        ->and(Tugas::where('induk_id', $masuk->id)->whereNull('pic_user_id')->value('pic_jabatan_id'))->toBe($this->jKetua->id);
});

test('bebas tugas disetujui atasan: tidak menerima instruksi dan tidak dinilai', function () {
    // Rekap sebelum persetujuan sudah ada -> nanti dihapus
    app(EvaluasiService::class)->hitungRekap(today());
    expect(RekapHarian::where('user_id', $this->staf1->id)->exists())->toBeTrue();

    // Staf mengajukan sakit 2 hari ke Ketua Tim
    masukSebagai($this->staf1);
    $c = Livewire::test('pages::brief.bebas-tugas')->assertSet('tab', 'ajukan')
        ->set('jenis', 'sakit')->set('mulai', today()->toDateString())->set('sampai', today()->addDay()->toDateString())
        ->set('keterangan', 'Demam, istirahat sesuai surat dokter.')
        ->call('ajukan')->assertHasErrors('bukti')
        ->set('bukti', UploadedFile::fake()->image('surat-dokter.jpg'))
        ->call('ajukan')->assertHasNoErrors();
    $bt = BebasTugas::firstOrFail();
    expect($bt->status)->toBe('menunggu')->and($bt->atasan_jabatan_id)->toBe($this->jKetua->id)
        ->and(Notifikasi::where('jabatan_id', $this->jKetua->id)->where('jenis', 'bebas_tugas')->exists())->toBeTrue();
    // Rentang beririsan ditolak
    $c->set('jenis', 'izin')->set('mulai', today()->addDay()->toDateString())->set('sampai', today()->addDays(2)->toDateString())
        ->set('keterangan', 'Izin keluarga.')->set('bukti', UploadedFile::fake()->image('b.jpg'))
        ->call('ajukan')->assertHasErrors('mulai');

    // Bukti hanya untuk pengaju & atasan
    $this->get(route('bebas-tugas.bukti', $bt))->assertOk();
    masukSebagai($this->staf2);
    $this->get(route('bebas-tugas.bukti', $bt))->assertForbidden();

    // Ketua Tim memutus: tolak wajib catatan, lalu setujui
    masukSebagai($this->ketua);
    Livewire::test('pages::brief.bebas-tugas')->assertSet('tab', 'persetujuan')->assertSee('Staf Satu')
        ->call('putuskan', $bt->id, false)->assertHasErrors("catatan.{$bt->id}")
        ->call('putuskan', $bt->id, true)->assertHasNoErrors();
    expect($bt->fresh()->status)->toBe('disetujui')
        ->and(RekapHarian::where('user_id', $this->staf1->id)->exists())->toBeFalse();
    $this->get(route('bebas-tugas.bukti', $bt))->assertOk();

    // Tidak muncul sebagai penerima instruksi harian
    BebasTugas::lupakanCache();
    $bagi = Livewire::test('pages::brief.bagi-tugas');
    expect($bagi->instance()->anggota->keys()->all())->toBe(['u'.$this->staf2->id]);
    $bagi->assertSeeHtml('data-bebas-hari-ini')
        ->set('arahanTim', 'Arahan tim.')->set('baris.0.judul', 'Tugas untuk yang sakit')->set('baris.0.pic', 'u'.$this->staf1->id)
        ->call('bagikan')->assertHasErrors('baris.0.pic');

    // Tidak dinilai harian (rekap) maupun periodik (indikator berbasis rekap); hari setelah rentang dinilai lagi
    $rows = app(EvaluasiService::class)->hitungRekap(today())->pluck('user_id');
    expect($rows)->not->toContain($this->staf1->id)->toContain($this->staf2->id)
        ->and(app(EvaluasiService::class)->hitungRekap(today()->addDay())->pluck('user_id'))->not->toContain($this->staf1->id)
        ->and(app(EvaluasiService::class)->hitungRekap(today()->addDays(2))->pluck('user_id'))->toContain($this->staf1->id);

    // Hari Ini staf: tampil status bebas tugas, tanpa tombol SIAP
    masukSebagai($this->staf1);
    Livewire::test('pages::brief.hari-ini')->assertSeeHtml('data-bebas-tugas')->assertDontSeeHtml('data-siap-menunggu');

    // Pejabat bebas tugas (tanpa Plh): jabatannya tidak muncul sebagai penerima instruksi Eselon III & Kadis
    masukSebagai($this->ketua);
    $bk = app(BebasTugasService::class)->ajukan($this->ketua, ['jenis' => 'cuti', 'mulai' => today()->toDateString(), 'sampai' => today()->toDateString(), 'keterangan' => 'Cuti tahunan.'], UploadedFile::fake()->create('sk.pdf', 50, 'application/pdf'));
    masukSebagai($this->kabid);
    app(BebasTugasService::class)->putuskan($bk, true, $this->jKabid, $this->kabid);
    BebasTugas::lupakanCache();
    expect(Livewire::test('pages::brief.bagi-tugas')->instance()->anggota->keys()->all())->toBe(['u'.$this->stafKabid->id]);
    masukSebagai($this->kadis);
    expect(Livewire::test('pages::brief.arahan-kadis')->instance()->tujuanOpsi->pluck('id'))->not->toContain($this->jKetua->id)->toContain($this->jKabid->id);
    // Kadis tidak mengajukan (tanpa atasan), hanya memutus
    Livewire::test('pages::brief.bebas-tugas')->assertSet('tab', 'persetujuan');
});

test('instruksi Kadis menjadi tugas Eselon III, diteruskan berjenjang, laporannya diteruskan kembali s.d. Kadis', function () {
    $this->travelTo(Date::parse('next monday 08:00'));
    $svc = app(TugasService::class);
    $arahanSvc = app(ArahanService::class);

    // 1. Kadis mengirim instruksi prioritas -> menjadi tugas dari atasan milik jabatan Kabid
    masukSebagai($this->kadis);
    $arahan = $arahanSvc->kirim($this->jKadis, $this->kadis, 'Fokus hari ini: berkas lewat SLA.');
    $arahanSvc->instruksi($arahan, [['isi' => 'Tuntaskan 3 berkas lewat SLA.', 'tujuan_jabatan_id' => $this->jKabid->id, 'tenggat' => '12.00']]);
    $ins = $arahan->instruksi()->firstOrFail();
    $akar = Tugas::where('instruksi_id', $ins->id)->firstOrFail();
    expect($akar->pic_jabatan_id)->toBe($this->jKabid->id)->and($akar->pic_user_id)->toBeNull()
        ->and($akar->sumber)->toBe('prioritas')->and($akar->pemberi_jabatan_id)->toBe($this->jKadis->id);
    // Instruksi diperbarui selama belum ditindaklanjuti -> tugas ikut diperbarui
    $arahanSvc->instruksi($arahan, [['id' => $ins->id, 'isi' => 'Tuntaskan 4 berkas lewat SLA.', 'tujuan_jabatan_id' => $this->jKabid->id, 'tenggat' => '12.00']]);
    expect($akar->fresh()->judul)->toBe('Tuntaskan 4 berkas lewat SLA.');

    // 2. Kabid meneruskan ke Ketua Tim (terhitung mengerjakan, tepat waktu), Ketua Tim meneruskan ke staf
    masukSebagai($this->kabid);
    // Tombol "SIAP, tindak lanjuti" & "Laporkan sendiri" sudah tidak ada: tugasnya ada di Hari Ini
    Livewire::test('pages::brief.bagi-tugas')->assertDontSee('SIAP, tindak lanjuti')->assertDontSee('Laporkan sendiri')
        ->assertSee('Tuntaskan 4 berkas lewat SLA.')
        ->set("alihKe.{$akar->id}", 'j'.$this->jKetua->id)->call('alihkan', $akar->id);
    $akar->refresh();
    expect($akar->status)->toBe('dialihkan')->and($akar->tepat_waktu)->toBeTrue()
        ->and($ins->fresh()->ditanggapi_at)->not->toBeNull();
    $this->get(route('lapor', $akar))->assertForbidden(); // sudah diteruskan, tidak dilaporkan langsung
    Livewire::test('pages::brief.hari-ini')->assertSee('Diteruskan ke Ketua Tim Perizinan')->assertSee('1 dari 1 dilaporkan');
    $tKetua = $akar->anak()->firstOrFail();

    masukSebagai($this->ketua);
    Livewire::test('pages::brief.bagi-tugas')->set("alihKe.{$tKetua->id}", 'u'.$this->staf1->id)->call('alihkan', $tKetua->id);
    $tStaf = $tKetua->fresh()->anak()->firstOrFail();
    expect($tStaf->pic_user_id)->toBe($this->staf1->id)->and($tStaf->instruksi_id)->toBe($ins->id);

    // Kadis memantau: diteruskan ke Kabid -> Ketua Tim -> staf
    masukSebagai($this->kadis);
    Livewire::test('pages::brief.arahan-kadis')->assertSeeHtml('data-jejak="'.$akar->id.'"')->assertSee('Staf Satu');
    Livewire::test('pages::brief.verifikasi')->assertSeeHtml('data-pantau')->assertSee('Ketua Uji')->assertSee('Staf Satu');

    // 3. Staf melapor -> diverifikasi Ketua Tim (pemberi), lalu diteruskan ke Kabid
    $this->travel(60)->minutes();
    $lStaf = $svc->lapor($tStaf, $this->staf1, $this->jStaf, ['status_hasil' => 'tuntas', 'hasil' => '4 berkas izin terbit.']);
    expect($lStaf->tujuan_jabatan_id)->toBe($this->jKetua->id);
    masukSebagai($this->ketua);
    $v = Livewire::test('pages::brief.verifikasi')->call('putuskan', $lStaf->id, 'diterima')
        ->set('filter', 'teruskan')->assertSeeHtml('data-teruskan="'.$lStaf->id.'"')
        ->set("pengantar.{$lStaf->id}", 'Sudah dicek, berkas lengkap.')->call('teruskan', $lStaf->id)->assertHasNoErrors();
    $lKetua = Laporan::where('asal_laporan_id', $lStaf->id)->firstOrFail();
    expect($lKetua->tugas_id)->toBe($tKetua->id)->and($lKetua->tujuan_jabatan_id)->toBe($this->jKabid->id)
        ->and($tKetua->fresh()->status)->toBe('dilaporkan')->and($tKetua->fresh()->tepat_waktu)->toBeTrue();
    $v->call('teruskan', $lStaf->id)->assertStatus(404); // tidak bisa diteruskan dua kali

    // 4. Kabid menerima lalu meneruskan ke Kadis
    masukSebagai($this->kabid);
    Livewire::test('pages::brief.verifikasi')->assertSeeHtml('data-laporan-diteruskan')->assertSee('Sudah dicek, berkas lengkap.')
        ->call('putuskan', $lKetua->id, 'diterima')->call('teruskan', $lKetua->id);
    $lKabid = Laporan::where('asal_laporan_id', $lKetua->id)->firstOrFail();
    expect($tKetua->fresh()->status)->toBe('tuntas')
        ->and($lKabid->tugas_id)->toBe($akar->id)->and($lKabid->tujuan_jabatan_id)->toBe($this->jKadis->id)
        ->and($akar->fresh()->status)->toBe('dilaporkan');

    // 5. Kadis mengembalikan (wajib catatan), Kabid meneruskan ulang, Kadis menerima -> instruksi tuntas
    masukSebagai($this->kadis);
    expect(Akses::boleh('verifikasi'))->toBeTrue();
    $k = Livewire::test('pages::brief.verifikasi')->assertSee('4 berkas izin terbit.')
        ->call('putuskan', $lKabid->id, 'dikembalikan')->assertHasErrors("catatan.{$lKabid->id}")
        ->set("catatan.{$lKabid->id}", 'Lampirkan nomor izin.')->call('putuskan', $lKabid->id, 'dikembalikan');
    expect($akar->fresh()->status)->toBe('dikembalikan')->and($ins->fresh()->status)->not->toBe('tuntas')
        ->and($k->instance()->bolehTeruskan)->toBeFalse();
    masukSebagai($this->kabid);
    Livewire::test('pages::brief.verifikasi')->call('teruskan', $lKetua->id)->assertHasNoErrors();
    $lKabid2 = Laporan::where('asal_laporan_id', $lKetua->id)->where('verifikasi', 'menunggu')->firstOrFail();
    masukSebagai($this->kadis);
    Livewire::test('pages::brief.verifikasi')->call('putuskan', $lKabid2->id, 'diterima');
    expect($akar->fresh()->status)->toBe('tuntas')
        ->and($ins->fresh()->status)->toBe('tuntas')->and($ins->fresh()->tindak_lanjut)->toBe('4 berkas izin terbit.');

    // 6. Penerus terhitung mengerjakan: tugas & laporan tercatat di rekap Kabid dan Ketua Tim
    $rows = app(EvaluasiService::class)->hitungRekap(today())->keyBy('user_id');
    expect($rows[$this->kabid->id]['tugas_total'])->toBeGreaterThanOrEqual(1)->and($rows[$this->kabid->id]['laporan'])->toBeGreaterThanOrEqual(1)
        ->and($rows[$this->ketua->id]['tugas_tuntas'])->toBeGreaterThanOrEqual(1)->and($rows[$this->ketua->id]['laporan'])->toBe(1);

    // 7. Laporan atas tugas khusus Ketua Tim (tanpa induk) diteruskan sebagai laporan informatif ke Kabid
    $tk = $svc->beriTugas(['judul' => 'Rekap pemohon'], $this->jKetua, $this->ketua, $this->staf2);
    $l2 = $svc->lapor($tk, $this->staf2, $this->jStaf, ['status_hasil' => 'tuntas', 'hasil' => 'Rekap selesai.']);
    $svc->verifikasi($l2, 'diterima', $this->jKetua, $this->ketua);
    $f = $svc->teruskanLaporan($l2->fresh(), $this->jKetua, $this->ketua);
    expect($f->tugas_id)->toBe($tk->id)->and($f->tujuan_jabatan_id)->toBe($this->jKabid->id);
    $svc->verifikasi($f, 'dikembalikan', $this->jKabid, $this->kabid, 'Kurang rinci');
    expect($tk->fresh()->status)->toBe('tuntas'); // status tugas staf tidak berubah oleh penerusan informatif
});

test('pelapor tetap melihat bukti dan dapat merevisi laporan sebelum diverifikasi', function () {
    Storage::fake('local');
    Storage::fake('public');
    $t = app(TugasService::class)->beriTugas(['judul' => 'Foto loket layanan'], $this->jKetua, $this->ketua, $this->staf1);

    // Kirim laporan dengan 2 bukti
    masukSebagai($this->staf1);
    Livewire::test('pages::brief.lapor', ['tugas' => $t])
        ->set('hasil', 'Loket 1 dan 2 sudah difoto.')->set('statusHasil', 'sebagian')
        ->set('bukti', [UploadedFile::fake()->image('loket-1.jpg'), UploadedFile::fake()->create('daftar.pdf', 20, 'application/pdf')])
        ->call('kirim')->assertHasNoErrors();
    $l = Laporan::where('tugas_id', $t->id)->firstOrFail();
    [$b1, $b2] = $l->buktis->all();
    expect($l->jumlah_bukti)->toBe(2);

    // Setelah dikirim: laporan & bukti tetap terlihat, tersedia tombol revisi, tidak bisa kirim laporan ganda
    $c = Livewire::test('pages::brief.lapor', ['tugas' => $t->fresh()])
        ->assertSeeHtml('data-laporan-saya="'.$l->id.'"')->assertSeeHtml('data-bukti="'.$b1->id.'"')->assertSeeHtml('data-bukti="'.$b2->id.'"')
        ->assertSee('Loket 1 dan 2 sudah difoto.')->assertSeeHtml('data-revisi')
        ->set('hasil', 'Laporan ganda')->call('kirim');
    expect(Laporan::where('tugas_id', $t->id)->count())->toBe(1);
    Livewire::test('pages::brief.lapor')->assertSeeHtml('data-menunggu-verifikasi')->assertSee('Foto loket layanan');

    // Revisi: ubah hasil & status, hapus 1 bukti lama, tambah 1 bukti baru -> laporan yang sama diperbarui
    $c->call('mulaiRevisi')->assertSet('revisi', true)->assertSet('hasil', 'Loket 1 dan 2 sudah difoto.')
        ->assertSeeHtml('data-hapus-bukti="'.$b2->id.'"')
        ->call('tandaiHapusBukti', $b2->id)->assertSet('hapusBuktiLama', [$b2->id])
        ->set('hasil', 'Semua loket (1–4) sudah difoto.')->set('statusHasil', 'tuntas')
        ->set('bukti', [UploadedFile::fake()->image('loket-3-4.jpg')])
        ->call('simpanRevisi')->assertHasNoErrors()->assertSet('revisi', false);
    $l->refresh();
    expect(Laporan::where('tugas_id', $t->id)->count())->toBe(1)
        ->and($l->hasil)->toBe('Semua loket (1–4) sudah difoto.')->and($l->status_hasil)->toBe('tuntas')
        ->and($l->jumlah_bukti)->toBe(2)->and($l->jumlah_revisi)->toBe(1)->and($l->direvisi_at)->not->toBeNull()
        ->and($l->buktis->pluck('id'))->toContain($b1->id)->not->toContain($b2->id)
        ->and($t->fresh()->selesai_at)->not->toBeNull();
    Storage::disk('local')->assertMissing($b2->path);
    Storage::disk('local')->assertExists($b1->path);

    // Batas jumlah bukti tetap berlaku saat revisi
    $c->call('mulaiRevisi')->set('bukti', array_map(fn ($i) => UploadedFile::fake()->image("x$i.jpg"), range(1, 4)))
        ->call('simpanRevisi')->assertHasErrors('bukti')->call('batalRevisi');

    // Atasan melihat tanda direvisi; setelah diverifikasi laporan terkunci
    masukSebagai($this->ketua);
    Livewire::test('pages::brief.verifikasi')->assertSeeHtml('data-direvisi')->assertSee('Semua loket (1–4) sudah difoto.')
        ->call('putuskan', $l->id, 'diterima');
    masukSebagai($this->staf1);
    Livewire::test('pages::brief.lapor', ['tugas' => $t->fresh()])
        ->assertSee('Laporan diterima')->assertSeeHtml('data-bukti="'.$b1->id.'"')->assertDontSeeHtml('data-revisi')
        ->call('mulaiRevisi')->assertStatus(422);
    expect(fn () => app(TugasService::class)->revisiLaporan($l->fresh(), $this->staf1, $this->jStaf, ['hasil' => 'x', 'status_hasil' => 'tuntas']))
        ->toThrow(HttpException::class);
});

test('dashboard staf menampilkan lampiran tugas dan bukti laporan pada riwayat', function () {
    Storage::fake('public');
    $svc = app(TugasService::class);
    $path = UploadedFile::fake()->create('format.pdf', 10, 'application/pdf')->store('tugas-lampiran', 'local');
    $t = $svc->beriTugas(['judul' => 'Susun surat balasan', 'lampiran_path' => $path, 'lampiran_nama' => 'Format Surat.pdf'], $this->jKetua, $this->ketua, $this->staf1);
    $l = $svc->lapor($t, $this->staf1, $this->jStaf, ['status_hasil' => 'tuntas', 'hasil' => 'Surat terkirim.']);
    $svc->simpanBukti($l, [UploadedFile::fake()->image('surat.jpg'), UploadedFile::fake()->create('tanda-terima.pdf', 5, 'application/pdf')]);
    $tanpa = $svc->beriTugas(['judul' => 'Tugas tanpa lampiran'], $this->jKetua, $this->ketua, $this->staf1);

    masukSebagai($this->staf1);
    $c = Livewire::test('pages::brief.dashboard-saya')
        ->assertSeeHtml('data-lampiran-tugas="'.$t->id.'"')->assertSee('Format Surat.pdf')
        ->assertSee('Bukti laporan (2)')->assertDontSeeHtml('data-lampiran-tugas="'.$tanpa->id.'"');
    foreach ($l->buktis as $b) {
        $c->assertSeeHtml('data-bukti="'.$b->id.'"');
    }
    $this->get(route('tugas.lampiran', $t))->assertOk();
});

/** Aktifkan gateway WA palsu; semua pengguna uji diberi nomor WA. */
function waAktif(array $users): void
{
    Http::fake(['wa.test/*' => Http::response(['data' => ['key' => ['id' => 'WAID']]])]);
    Pengaturan::set('wa.host', 'https://wa.test');
    Pengaturan::set('wa.session', 'brief');
    WhatsAppService::simpanApiKey('wag_uji');
    Pengaturan::set('wa.aktif', '1');
    foreach ($users as $i => $u) {
        $u->update(['no_wa' => '08123456780'.$i]);
    }
}

test('setiap notifikasi dan pesan BRIEF juga dikirim ke WhatsApp penerimanya', function () {
    $wa = fn (User $u, ?string $jenis = null) => WhatsappPesan::where('user_id', $u->id)->when($jenis, fn ($q) => $q->where('jenis', $jenis))->get();
    waAktif([$this->kabid, $this->ketua, $this->staf1, $this->staf2]);
    $svc = app(TugasService::class);

    // Notifikasi ke staf (user) -> WA ke staf; isi notifikasi ikut terkirim
    $svc->beriTugas(['judul' => 'Rekap berkas masuk'], $this->jKetua, $this->ketua, $this->staf1);
    expect($wa($this->staf1, 'tugas'))->toHaveCount(1)
        ->and($wa($this->staf1, 'tugas')->first()->status)->toBe('terkirim')
        ->and($wa($this->staf1, 'tugas')->first()->teks)->toContain('Tugas baru dari Ketua Tim Perizinan')->toContain('Rekap berkas masuk');

    // Notifikasi ke jabatan pejabat -> pemegang + Plh aktif
    $this->jKetua->update(['plh_user_id' => $this->staf2->id, 'plh_mulai' => today()->subDay(), 'plh_sampai' => today()->addDay()]);
    Notifikasi::kirim($this->jKetua->fresh(), null, 'Laporan diteruskan', 'Uji', null, 'verifikasi');
    expect($wa($this->ketua, 'verifikasi'))->toHaveCount(1)->and($wa($this->staf2, 'verifikasi'))->toHaveCount(1);

    // Pengguna tanpa nomor WA dilewati tanpa mengotori log
    $this->stafKabid->update(['no_wa' => null]);
    Notifikasi::kirim(null, $this->stafKabid, 'Info', 'Uji', null, 'evaluasi');
    expect($wa($this->stafKabid))->toHaveCount(0);

    // Notifikasi yang sudah punya WA khusus tidak dicerminkan (tanpaWa)
    Notifikasi::tanpaWa(fn () => Notifikasi::kirim(null, $this->staf1, 'Disposisi', 'Uji', null, 'surat'));
    expect($wa($this->staf1, 'surat'))->toHaveCount(0)
        ->and(Notifikasi::where('user_id', $this->staf1->id)->where('jenis', 'surat')->exists())->toBeTrue(); // tetap ada di aplikasi

    // Pesan langsung: isi lengkap ke penerima + tembusan ke atasannya
    $panjang = str_repeat('Mohon arahan berjenjang dikirim tepat waktu. ', 6);
    PesanLangsung::create(['jenis' => 'teguran', 'pengirim_jabatan_id' => $this->jKadis->id, 'pengirim_user_id' => $this->kadis->id,
        'penerima_jabatan_id' => $this->jKetua->id, 'tembusan_jabatan_id' => $this->jKabid->id, 'isi' => $panjang, 'kanal' => 'brief+wa', 'konteks' => 'Arahan berjenjang']);
    expect($wa($this->ketua, 'teguran')->first()->teks)->toContain('Teguran dari Kepala Dinas')->toContain(trim($panjang))
        ->and($wa($this->kabid, 'teguran')->first()->teks)->toContain('Tembusan');

    // Kategori dapat dimatikan; WA nonaktif -> tidak ada yang dikirim
    Pengaturan::set('wa.kategori_mati', 'tugas');
    $svc->beriTugas(['judul' => 'Tugas kedua'], $this->jKetua, $this->ketua, $this->staf1);
    expect($wa($this->staf1, 'tugas'))->toHaveCount(1);
    Pengaturan::set('wa.kategori_mati', null);
    Pengaturan::set('wa.aktif', '0');
    $svc->beriTugas(['judul' => 'Tugas ketiga'], $this->jKetua, $this->ketua, $this->staf1);
    expect($wa($this->staf1, 'tugas'))->toHaveCount(1);
});

test('pengingat belum memberi tugas dan SIAP dikirim 15 menit sebelum batas ke aplikasi dan WhatsApp', function () {
    waAktif([$this->kabid, $this->ketua, $this->staf1, $this->staf2, $this->stafKabid]);
    $proses = app(ProsesService::class);
    $notif = fn (string $jenis) => Notifikasi::where('jenis', $jenis);
    expect(ProsesService::jamJadwal(ProsesService::daftar()['pengingat_eselon3'][1]))->toBe('07.30')
        ->and(ProsesService::jamJadwal(ProsesService::daftar()['pengingat_eselon4'][1]))->toBe('08.00')
        ->and(ProsesService::jamJadwal(ProsesService::daftar()['pengingat_siap'][1]))->toBe('07.45');

    // 07.30: Kabid sama sekali belum memberi tugas -> diingatkan sekali (aplikasi + WhatsApp)
    $senin = Date::parse('next monday');
    $this->travelTo($senin->setTime(7, 30));
    $proses->jalankan('pengingat_eselon3');
    expect($notif('pengingat_bagi')->where('jabatan_id', $this->jKabid->id)->first()?->isi)->toContain('Batas memberi tugas pukul 07.45')
        ->and(WhatsappPesan::where('user_id', $this->kabid->id)->where('jenis', 'pengingat_bagi')->exists())->toBeTrue();
    $proses->jalankan('pengingat_eselon3'); // tidak dobel
    expect($notif('pengingat_bagi')->where('jabatan_id', $this->jKabid->id)->count())->toBe(1);

    // 07.45: SIAP -> semua yang bertugas dan belum SIAP (staf maupun pejabat); yang SIAP / bebas tugas dilewati
    Siap::create(['user_id' => $this->staf1->id, 'jabatan_id' => $this->jStaf->id, 'tanggal' => today(), 'waktu' => now()]);
    BebasTugas::create(['user_id' => $this->staf2->id, 'jabatan_id' => $this->jStaf->id, 'atasan_jabatan_id' => $this->jKetua->id, 'jenis' => 'sakit',
        'mulai' => today(), 'sampai' => today(), 'keterangan' => 'Sakit.', 'bukti_path' => 'x', 'bukti_nama' => 'x', 'status' => 'disetujui']);
    BebasTugas::lupakanCache();
    $this->travelTo($senin->setTime(7, 45));
    $proses->jalankan('pengingat_siap');
    expect($notif('pengingat_siap')->pluck('user_id')->sort()->values()->all())->toBe(collect([$this->kabid->id, $this->ketua->id, $this->stafKabid->id])->sort()->values()->all())
        ->and(WhatsappPesan::where('user_id', $this->stafKabid->id)->where('jenis', 'pengingat_siap')->first()?->teks)->toContain('Batas SIAP pukul 08.00');

    // 08.00: Ketua Tim sudah mengirim arahan tim -> tidak diingatkan
    $this->travelTo($senin->setTime(7, 55));
    app(ArahanService::class)->kirim($this->jKetua, $this->ketua, 'Kerjakan berkas loket.');
    $this->travelTo($senin->setTime(8, 0));
    $proses->jalankan('pengingat_eselon4');
    expect($notif('pengingat_bagi')->where('jabatan_id', $this->jKetua->id)->exists())->toBeFalse();
});

test('bukti laporan disimpan privat dan hanya dibuka lewat rute berhak akses', function () {
    Storage::fake('local');
    Storage::fake('public');
    $t = app(TugasService::class)->beriTugas(['judul' => 'Foto spanduk layanan'], $this->jKetua, $this->ketua, $this->staf1);
    masukSebagai($this->staf1);
    Livewire::test('pages::brief.lapor', ['tugas' => $t])
        ->set('hasil', 'Spanduk terpasang.')->set('statusHasil', 'tuntas')
        ->set('bukti', [UploadedFile::fake()->image('spanduk.jpg'), UploadedFile::fake()->create('berita acara.pdf', 20, 'application/pdf')])
        ->call('kirim')->assertHasNoErrors();
    [$gambar, $dok] = Laporan::where('tugas_id', $t->id)->firstOrFail()->buktis->all();

    // Tidak ada di disk publik; URL bukan /storage/...
    Storage::disk('local')->assertExists($gambar->path);
    Storage::disk('public')->assertMissing($gambar->path);
    expect($gambar->url())->toBe('/laporan/bukti/'.$gambar->id)->not->toContain('/storage/');

    // Pelapor: pratinjau inline & unduh
    $this->get($gambar->url())->assertOk()->assertHeader('Content-Disposition', 'inline; filename=spanduk.jpg');
    expect($this->get($dok->urlUnduh())->assertOk()->headers->get('Content-Disposition'))->toStartWith('attachment;');
    Livewire::test('pages::brief.lapor', ['tugas' => $t->fresh()])->assertSeeHtml('href="'.$dok->urlUnduh().'"');

    // Atasan pemberi tugas / verifikator boleh; staf lain tidak; tamu diarahkan login
    masukSebagai($this->ketua);
    $this->get($dok->url())->assertOk();
    masukSebagai($this->staf2);
    $this->get($gambar->url())->assertForbidden();
    auth()->logout();
    $this->get($gambar->url())->assertRedirect();

    // Berkas lama yang masih di disk publik (belum dipindah) tetap terbaca lewat rute yang sama
    Storage::disk('public')->put('bukti/lama.jpg', 'isi-lama');
    $lama = $gambar->laporan->buktis()->create(['path' => 'bukti/lama.jpg', 'nama' => 'lama.jpg', 'mime' => 'image/jpeg', 'ukuran' => 8]);
    masukSebagai($this->staf1);
    expect($this->get($lama->url())->assertOk()->streamedContent())->toBe('isi-lama');
});
