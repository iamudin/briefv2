<?php

use Anthropic\Client;
use App\Enums\Role;
use App\Jobs\AnalisaBriefAi;
use App\Models\AnalisaBrief;
use App\Models\Jabatan;
use App\Models\Pengaturan;
use App\Models\RekapHarian;
use App\Models\Unit;
use App\Models\User;
use App\Services\AnalisaBriefService;
use App\Services\EvaluasiService;
use App\Support\Akses;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Date;
use Livewire\Livewire;

/**
 * Nilai BRIEF di Dashboard Akuntabilitas: tiap huruf dapat diketuk, menampilkan asal skor,
 * dan Kesimpulan / Penyebab / Upaya diisi analisa Claude lewat Anthropic API.
 * Panggilan API dipalsukan (Guzzle MockHandler) sehingga tidak ada permintaan sungguhan.
 */
function klienClaudePalsu(array $respons, ArrayObject $riwayat): Client
{
    $stack = HandlerStack::create(new MockHandler($respons));
    $stack->push(Middleware::history($riwayat));

    return new Client(apiKey: 'sk-ant-uji', requestOptions: ['transporter' => new Guzzle(['handler' => $stack]), 'maxRetries' => 0]);
}

function jawabanClaude(array $isi, string $stop = 'end_turn'): Response
{
    return new Response(200, ['content-type' => 'application/json'], json_encode([
        'id' => 'msg_uji', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($isi)]],
        'stop_reason' => $stop, 'stop_sequence' => null,
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 800],
    ]));
}

beforeEach(function () {
    $this->travelTo(Date::parse('next wednesday 10:00'));
    $unit = Unit::create(['nama' => 'Bidang Pelayanan', 'singkatan' => 'Yan', 'jenis' => 'bidang']);
    $j = fn (string $nama, string $jenjang, ?Jabatan $atasan) => Jabatan::create(['nama' => $nama, 'jenjang' => $jenjang, 'unit_id' => $unit->id, 'atasan_id' => $atasan?->id]);
    $this->jKadis = $j('Kepala Dinas', 'kadis', null);
    $this->jKabid = $j('Kepala Bidang Pelayanan', 'eselon3', $this->jKadis);
    $this->jStaf = $j('Analis Perizinan', 'staf', $this->jKabid);
    $this->kadis = User::factory()->create(['name' => 'Kadis Uji', 'jabatan_id' => $this->jKadis->id]);
    $this->kabid = User::factory()->create(['name' => 'Kabid Uji', 'jabatan_id' => $this->jKabid->id]);
    $this->staf = collect(['Rahmat Rahasia', 'Sari Rahasia'])->map(fn ($n) => User::factory()->create(['name' => $n, 'nip' => '19900101202001100'.strlen($n), 'jabatan_id' => $this->jStaf->id]));
    $this->super = User::factory()->create(['name' => 'Super Uji', 'role' => Role::SuperAdmin]);
    $this->admin = User::factory()->create(['name' => 'Admin Uji', 'role' => Role::Admin]);

    // Rekap Senin & Selasa: satu staf rajin, satu belum menuntaskan tugas
    foreach ([today()->startOfWeek(), today()->startOfWeek()->addDay()] as $t) {
        foreach ($this->staf as $i => $u) {
            RekapHarian::create(['tanggal' => $t, 'user_id' => $u->id, 'jabatan_id' => $this->jStaf->id, 'unit_id' => $unit->id,
                'siap' => true, 'siap_tepat' => $i === 0, 'siap_wajib' => true, 'lokasi' => 'radius',
                'tugas_total' => 2, 'tugas_tuntas' => $i === 0 ? 2 : 0, 'tugas_tepat' => $i === 0 ? 2 : 0, 'laporan' => $i === 0 ? 2 : 0, 'laporan_bukti' => $i === 0 ? 1 : 0]);
        }
    }

    $this->masuk = function (User $u) {
        Akses::reset();
        session()->forget('jabatan_aktif');
        $this->actingAs($u);
    };
    $this->aktifkanAi = function () {
        AnalisaBriefService::simpanApiKey('sk-ant-uji');
        Pengaturan::set('ai.aktif', '1');
    };
});

test('nilai BRIEF memuat komponen berbobot yang menjumlah ke skornya', function () {
    $n = app(EvaluasiService::class)->nilaiBrief(today()->startOfWeek(), today());

    expect(array_keys($n))->toBe(['B', 'R', 'I', 'E', 'F']);
    foreach ($n as [$nama, $skor, $ringkas, $komp]) {
        expect(collect($komp)->sum('bobot'))->toBe(100)
            ->and($skor)->toBe((int) round(collect($komp)->sum(fn ($c) => $c['nilai'] * $c['bobot'] / 100)));
    }
    expect($n['E'][3][0])->toMatchArray(['nama' => 'Tugas tuntas tepat waktu', 'bobot' => 70, 'nilai' => 50]);
});

test('super admin menyimpan API key terenkripsi, model, dan kedalaman analisa', function () {
    config(['services.anthropic.key' => null]);
    ($this->masuk)($this->super);

    Livewire::test('pages::admin.ai')->assertSee('Analisa AI nonaktif')
        ->set('aktif', true)->call('simpan')->assertHasErrors('apiKey') // aktif tanpa key ditolak
        ->set('apiKey', 'sk-ant-rahasia-123')->set('model', 'claude-sonnet-5-5')->set('effort', 'medium')
        ->call('simpan')->assertHasNoErrors()->assertSet('apiKey', '')->assertSee('Analisa AI aktif');

    expect(Pengaturan::get('ai.api_key'))->not->toContain('sk-ant-rahasia')
        ->and(AnalisaBriefService::apiKey())->toBe('sk-ant-rahasia-123')
        ->and(AnalisaBriefService::model())->toBe('claude-sonnet-5-5')
        ->and(AnalisaBriefService::effort())->toBe('medium')
        ->and(AnalisaBriefService::aktif())->toBeTrue();

    Livewire::test('pages::admin.ai')->set('model', 'gpt-x')->call('simpan')->assertHasErrors('model');
    Livewire::test('pages::admin.ai')->call('hapusKey');
    expect(AnalisaBriefService::apiKey())->toBeNull()->and(AnalisaBriefService::aktif())->toBeFalse();

    ($this->masuk)($this->admin);
    $this->get('/admin/ai')->assertForbidden();
});

test('huruf BRIEF dapat diketuk dan menampilkan asal skor; tanpa AI aktif tombol analisa tidak muncul', function () {
    ($this->masuk)($this->kadis);

    Livewire::test('pages::brief.dashboard')->assertSee('Nilai BRIEF minggu ini')
        ->call('bukaNilai', 'E')->assertSet('huruf', 'E')
        ->assertSee('Nilai E · Efektif')->assertSee('Dari mana skor ini')
        ->assertSee('Tugas tuntas tepat waktu')->assertSee('bobot 70%')
        ->assertSee('Upaya yang perlu Kepala Dinas lakukan')
        ->assertSee('Analisa AI belum aktif')->assertDontSee('Analisa dengan AI')
        ->call('bukaNilai', 'X')->assertSet('huruf', null)->assertSee('Evaluasi kinerja kantor');

    $this->get('/dashboard?nilai=R')->assertOk()->assertSee('Nilai R · Responsif');
});

test('analisa diminta: data olahan tersimpan tanpa identitas pegawai lalu Claude dipanggil setelah respons', function () {
    ($this->aktifkanAi)();
    Bus::fake();
    ($this->masuk)($this->kadis);

    $c = Livewire::test('pages::brief.dashboard')->call('bukaNilai', 'I')->assertSee('Analisa dengan AI')
        ->call('analisaAi')->assertSee('Claude sedang menganalisa data');

    $a = AnalisaBrief::sole();
    expect($a)->huruf->toBe('I')->status->toBe('proses')->lingkup->toBe('kantor')->diminta_oleh->toBe($this->kadis->id)
        ->and($a->minggu->toDateString())->toBe(today()->startOfWeek()->toDateString())
        ->and($a->data['nilai']['komponen'])->toHaveCount(3)
        ->and($a->data['per_unit'][0]['unit'])->toBe('Bidang Pelayanan')
        ->and($a->data['per_hari'])->toHaveCount(3);
    $json = json_encode($a->data);
    expect($json)->not->toContain('Rahmat')->not->toContain('Sari')->not->toContain('199001012020011');
    Bus::assertDispatchedAfterResponse(AnalisaBriefAi::class, fn ($j) => $j->analisaId === $a->id);

    // Ditekan lagi saat masih berjalan: tidak membuat permintaan baru
    $c->call('analisaAi');
    Bus::assertDispatchedAfterResponseTimes(AnalisaBriefAi::class, 1);
});

test('jawaban Claude mengisi kesimpulan, penyebab, dan upaya', function () {
    ($this->aktifkanAi)();
    Bus::fake();
    $riwayat = new ArrayObject;
    app()->instance(Client::class, klienClaudePalsu([jawabanClaude([
        'kesimpulan' => 'Efektif tertahan karena separuh tugas belum tuntas tepat waktu.',
        'penyebab' => ['Satu dari dua staf belum menuntaskan tugas.', 'Kemungkinan pembagian tugas belum merata.'],
        'upaya' => ['Minta Kabid meninjau tugas yang belum tuntas setiap siang.', 'Tegur staf yang dua hari tanpa laporan.', 'Bahas di rapat Jumat.'],
    ])], $riwayat));
    ($this->masuk)($this->kadis);

    $a = app(AnalisaBriefService::class)->minta('E', today(), null, $this->jKadis, $this->kadis);
    (new AnalisaBriefAi($a->id))->handle(app(AnalisaBriefService::class));

    expect($a->refresh())->status->toBe('selesai')->galat->toBeNull()
        ->kesimpulan->toStartWith('Efektif tertahan')->penyebab->toHaveCount(2)->upaya->toHaveCount(3)
        ->model->toBe('claude-opus-5-5')->token_masuk->toBe(1200)->token_keluar->toBe(800);

    $req = $riwayat[0]['request'];
    $body = json_decode((string) $req->getBody(), true);
    expect($req->getUri()->getPath())->toBe('/v1/messages')
        ->and($req->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01')
        ->and($body)->model->toBe('claude-opus-5-5')->fallbacks->toBe('default')->max_tokens->toBe(16000)
        ->and($body['thinking'])->toBe(['type' => 'adaptive'])
        ->and($body['output_config']['effort'])->toBe('high')
        ->and($body['output_config']['format']['type'])->toBe('json_schema')
        ->and($body['output_config']['format']['schema']['required'])->toBe(['kesimpulan', 'penyebab', 'upaya'])
        ->and($body['system'])->toContain('Kepala Dinas')
        ->and($body['messages'][0]['content'])->toContain('Analisa nilai E (Efektif)')->not->toContain('Rahmat');

    Livewire::test('pages::brief.dashboard')->call('bukaNilai', 'E')
        ->assertSee('Efektif tertahan karena separuh tugas')->assertSee('Kemungkinan pembagian tugas belum merata.')
        ->assertSee('Tegur staf yang dua hari tanpa laporan.')->assertSee('Analisa ulang')->assertSee('Claude Opus 5.5');
});

test('kegagalan API dan jawaban tak terbaca dicatat dengan pesan yang jelas', function (Response $res, string $pesan) {
    ($this->aktifkanAi)();
    Bus::fake();
    app()->instance(Client::class, klienClaudePalsu([$res], new ArrayObject));
    ($this->masuk)($this->kadis);

    $a = app(AnalisaBriefService::class)->minta('B', today(), null, $this->jKadis, $this->kadis);
    app(AnalisaBriefService::class)->jalankan($a);

    expect($a->refresh())->status->toBe('gagal')->galat->toContain($pesan)->kesimpulan->toBeNull();
    Livewire::test('pages::brief.dashboard')->call('bukaNilai', 'B')->assertSee('Analisa gagal.')->assertSee($pesan)->assertSee('Analisa dengan AI');
})->with([
    'key ditolak' => [new Response(401, ['content-type' => 'application/json'], '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'), 'API key ditolak'],
    'ditolak model' => [jawabanClaude([], 'refusal'), 'Claude menolak'],
    'bukan JSON' => [new Response(200, ['content-type' => 'application/json'], json_encode(['id' => 'm', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [['type' => 'text', 'text' => 'maaf']], 'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])), 'tidak dapat dibaca'],
]);

test('Kadis menjadikan upaya hasil analisa agenda arahan hari kerja berikutnya', function () {
    $a = AnalisaBrief::create(['huruf' => 'E', 'minggu' => today()->startOfWeek(), 'sampai' => today(), 'lingkup' => 'kantor', 'status' => 'selesai', 'skor' => 50,
        'kesimpulan' => 'Efektif rendah.', 'penyebab' => ['A'], 'upaya' => ['Tinjau tugas macet setiap Rabu.', 'Eskalasikan tugas yang macet dua hari.', 'Batasi tugas aktif.'], 'selesai_at' => now()]);
    ($this->masuk)($this->kadis);

    Livewire::test('pages::brief.dashboard')->call('bukaNilai', 'E')->assertSee('Jadikan agenda arahan besok')
        ->call('jadikanAgenda')->assertSee('Masuk agenda arahan Kamis');
    expect($a->refresh()->agenda_tanggal->toDateString())->toBe(today()->addDay()->toDateString());

    // Kamis pagi: muncul di halaman Arahan Kepala Dinas dan dapat disisipkan ke arahan umum
    $this->travelTo(today()->addDay()->setTime(6, 45));
    ($this->masuk)($this->kadis);
    Livewire::test('pages::brief.arahan-kadis')->assertSee('Agenda dari Nilai BRIEF')->assertSee('Eskalasikan tugas yang macet dua hari.')
        ->call('sisipkanAgenda', $a->id)->assertSet('umum', 'Fokus Efektif: Tinjau tugas macet setiap Rabu. Eskalasikan tugas yang macet dua hari.');

    // Jumat: agenda jatuh ke Senin; ditekan lagi = batal
    $this->travelTo(today()->addDay()->setTime(16, 0));
    ($this->masuk)($this->kadis);
    $c = Livewire::test('pages::brief.dashboard')->call('bukaNilai', 'E')->call('jadikanAgenda');
    expect($a->refresh()->agenda_tanggal->isMonday())->toBeTrue();
    $c->call('jadikanAgenda');
    expect($a->refresh()->agenda_tanggal)->toBeNull();

    // Kabid (lingkup bidang) tidak dapat mengubah agenda kantor
    ($this->masuk)($this->kabid);
    Livewire::test('pages::brief.dashboard')->call('bukaNilai', 'E')->assertDontSee('Jadikan agenda arahan besok')->call('jadikanAgenda');
    expect($a->refresh()->agenda_tanggal)->toBeNull();
});
