<?php

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\OverloadedException;
use Anthropic\Core\Exceptions\PaymentRequiredException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Jobs\AnalisaBriefAi;
use App\Models\AnalisaBrief;
use App\Models\Arahan;
use App\Models\AuditLog;
use App\Models\BebasTugas;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Pengaturan;
use App\Models\Tugas;
use App\Models\Unit;
use App\Models\User;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

/**
 * Analisa Nilai BRIEF dengan Claude (Anthropic API).
 *
 * Yang dikirim ke API hanya data olahan (persentase & jumlah per komponen, per unit, per hari);
 * tanpa nama pegawai, NIP, nomor WA, isi laporan, atau koordinat.
 */
class AnalisaBriefService
{
    /** Model yang dapat dipilih Super Admin: [nama, keterangan, harga input $/1 jt token, harga output $/1 jt token]. */
    public const MODEL = [
        'claude-opus-5-5' => ['Claude Opus 5.5', 'Paling cermat · disarankan', 4.00, 20.00],
        'claude-sonnet-5-5' => ['Claude Sonnet 5.5', 'Lebih cepat & hemat', 2.00, 10.00],
        'claude-haiku-5-5' => ['Claude Haiku 5.5', 'Tercepat & termurah', 0.10, 0.50],
    ];

    public const MODEL_BAWAAN = 'claude-opus-5-5';

    /** Kedalaman berpikir model (output_config.effort). */
    public const EFFORT = [
        'low' => 'Rendah · paling cepat',
        'medium' => 'Sedang',
        'high' => 'Tinggi · disarankan',
    ];

    /** Indikator penyusun tiap huruf (kunci EvaluasiService::INDIKATOR). */
    public const INDIKATOR_HURUF = [
        'B' => ['merata', 'tuntas'],
        'R' => ['siap', 'arahan'],
        'I' => ['lapor', 'bukti', 'lokasi'],
        'E' => ['tuntas'],
        'F' => ['arahan'],
    ];

    // ---------------------------------------------------------------- pengaturan

    public static function apiKey(): ?string
    {
        $simpan = Pengaturan::get('ai.api_key');
        if (filled($simpan)) {
            try {
                return Crypt::decryptString($simpan);
            } catch (Throwable) {
                return null;
            }
        }

        return config('services.anthropic.key') ?: null;
    }

    public static function simpanApiKey(?string $key): void
    {
        Pengaturan::set('ai.api_key', filled($key) ? Crypt::encryptString(trim($key)) : null);
    }

    /** 'tersimpan' (di pengaturan, terenkripsi), 'env' (ANTHROPIC_API_KEY), atau null. */
    public static function sumberKey(): ?string
    {
        if (filled(Pengaturan::get('ai.api_key'))) {
            return 'tersimpan';
        }

        return config('services.anthropic.key') ? 'env' : null;
    }

    public static function model(): string
    {
        $m = Pengaturan::get('ai.model');

        return isset(self::MODEL[$m]) ? $m : self::MODEL_BAWAAN;
    }

    public static function effort(): string
    {
        $e = Pengaturan::get('ai.effort');

        return isset(self::EFFORT[$e]) ? $e : 'high';
    }

    public static function aktif(): bool
    {
        return Pengaturan::get('ai.aktif') === '1' && filled(self::apiKey());
    }

    /** Klien Anthropic (dipakai lewat container agar dapat diganti saat pengujian). */
    public static function buatKlien(): Client
    {
        return new Client(apiKey: self::apiKey() ?? '', requestOptions: ['timeout' => 240.0, 'maxRetries' => 2]);
    }

    /** Perkiraan biaya (USD) dari jumlah token & model. */
    public static function biaya(?string $model, int $masuk, int $keluar): float
    {
        $kunci = collect(array_keys(self::MODEL))->first(fn ($k) => $model && str_starts_with($model, $k)) ?? self::MODEL_BAWAAN;
        [, , $in, $out] = self::MODEL[$kunci];

        return $masuk / 1_000_000 * $in + $keluar / 1_000_000 * $out;
    }

    /** Cek API key & akses model tanpa biaya token (GET /v1/models/{model}). */
    public function ujiKoneksi(): array
    {
        if (blank(self::apiKey())) {
            return [false, 'API key belum diisi.'];
        }
        try {
            $info = app(Client::class)->models->retrieve(self::model());

            return [true, 'Terhubung. Model '.($info->displayName ?? self::model()).' dapat dipakai.'];
        } catch (Throwable $e) {
            return [false, $this->pesanGalat($e)];
        }
    }

    // ---------------------------------------------------------------- alur analisa

    /**
     * Siapkan data olahan & tandai analisa "proses"; panggilan ke Claude berjalan setelah
     * respons dikirim ke browser (tidak terkena batas waktu request), halaman memantau statusnya.
     */
    public function minta(string $huruf, CarbonInterface $sampai, ?array $lingkup, ?Jabatan $jabatan, User $user): AnalisaBrief
    {
        $minggu = $sampai->startOfWeek();
        $kunci = AnalisaBrief::kunciLingkup($lingkup, $jabatan?->id);
        $a = AnalisaBrief::firstOrNew(['huruf' => $huruf, 'minggu' => $minggu->toDateString(), 'lingkup' => $kunci]);
        if ($a->exists && $a->sedangProses()) {
            return $a;
        }

        $data = $this->data($huruf, $minggu, $sampai, $lingkup, $lingkup === null ? 'Kepala Dinas' : ($jabatan?->nama ?? 'pimpinan unit'));
        $a->fill([
            'sampai' => $sampai->toDateString(), 'status' => 'proses', 'galat' => null, 'skor' => $data['nilai']['skor'],
            'data' => $data, 'diminta_oleh' => $user->id, 'diminta_at' => now(),
        ])->save();
        AuditLog::catat('analisa_ai', $a, ['huruf' => $huruf, 'minggu' => $minggu->toDateString(), 'lingkup' => $kunci, 'model' => self::model()]);

        AnalisaBriefAi::dispatchAfterResponse($a->id);

        return $a;
    }

    /** Kirim data ke Claude dan simpan kesimpulan, penyebab, upaya. */
    public function jalankan(AnalisaBrief $a): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        ignore_user_abort(true);

        try {
            if (! self::aktif()) {
                throw new RuntimeException('Analisa AI belum diaktifkan atau API key belum diisi.');
            }
            $res = app(Client::class)->beta->messages->create(
                maxTokens: 16000,
                messages: [['role' => 'user', 'content' => $this->pesan($a->data ?? [])]],
                model: self::model(),
                system: $this->instruksiSistem($a->data['audiens'] ?? 'Kepala Dinas'),
                thinking: ['type' => 'adaptive'],
                outputConfig: ['effort' => self::effort(), 'format' => ['type' => 'json_schema', 'schema' => self::SKEMA]],
                // Bila model utama menolak karena kebijakan, API mencoba model cadangan bawaannya.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );

            if ($res->stopReason === 'refusal') {
                throw new RuntimeException('Claude menolak menganalisa data ini. Coba analisa ulang atau ganti model.');
            }
            if ($res->stopReason === 'max_tokens') {
                throw new RuntimeException('Jawaban Claude terpotong (batas token). Coba analisa ulang.');
            }
            $teks = collect($res->content)->first(fn ($b) => ($b->type ?? null) === 'text')?->text;
            $hasil = $this->bacaHasil((string) $teks);

            $a->update([
                'status' => 'selesai', 'galat' => null, 'selesai_at' => now(),
                'kesimpulan' => $hasil['kesimpulan'], 'penyebab' => $hasil['penyebab'], 'upaya' => $hasil['upaya'],
                'model' => $res->model,
                'token_masuk' => $res->usage->inputTokens + (int) $res->usage->cacheReadInputTokens + (int) $res->usage->cacheCreationInputTokens,
                'token_keluar' => $res->usage->outputTokens,
            ]);
        } catch (Throwable $e) {
            report($e);
            $a->update(['status' => 'gagal', 'galat' => $this->pesanGalat($e), 'selesai_at' => now()]);
        }
    }

    /** Validasi & rapikan JSON jawaban Claude. */
    public function bacaHasil(string $teks): array
    {
        $j = json_decode(trim($teks), true);
        if (! is_array($j) || blank($j['kesimpulan'] ?? null)) {
            throw new RuntimeException('Jawaban Claude tidak dapat dibaca. Coba analisa ulang.');
        }
        $daftar = fn ($v, int $maks) => collect(is_array($v) ? $v : [])->map(fn ($x) => trim((string) $x))->filter()->take($maks)->values()->all();

        $hasil = ['kesimpulan' => trim((string) $j['kesimpulan']), 'penyebab' => $daftar($j['penyebab'] ?? [], 4), 'upaya' => $daftar($j['upaya'] ?? [], 5)];
        if (! $hasil['penyebab'] || ! $hasil['upaya']) {
            throw new RuntimeException('Jawaban Claude tidak lengkap (penyebab/upaya kosong). Coba analisa ulang.');
        }

        return $hasil;
    }

    public function pesanGalat(Throwable $e): string
    {
        return match (true) {
            $e instanceof AuthenticationException => 'API key ditolak (tidak valid atau sudah dicabut). Periksa di Master Data → Analisa AI.',
            $e instanceof PermissionDeniedException => 'API key tidak memiliki akses ke model ini. Pilih model lain atau periksa akun Anthropic.',
            $e instanceof NotFoundException => 'Model tidak ditemukan. Pilih model lain di Master Data → Analisa AI.',
            $e instanceof PaymentRequiredException => 'Saldo atau kredit akun Anthropic tidak mencukupi.',
            $e instanceof RateLimitException => 'Batas pemakaian API sedang tercapai. Coba lagi beberapa menit lagi.',
            $e instanceof OverloadedException, $e instanceof InternalServerException => 'Layanan Claude sedang sibuk. Coba lagi sebentar lagi.',
            $e instanceof BadRequestException => 'Permintaan ditolak API: '.str($e->getMessage())->limit(200),
            $e instanceof APIStatusException => 'Galat dari API Anthropic'.($e->status ? ' ('.$e->status.')' : '').'. Coba lagi.',
            $e instanceof APIConnectionException => 'Server tidak dapat terhubung ke api.anthropic.com. Periksa koneksi internet server.',
            $e instanceof RuntimeException => $e->getMessage(),
            default => 'Analisa gagal: '.str($e->getMessage())->limit(200),
        };
    }

    // ---------------------------------------------------------------- data olahan

    /** Data olahan satu huruf BRIEF untuk dianalisa (tanpa identitas pribadi). */
    public function data(string $h, CarbonInterface $dari, CarbonInterface $sampai, ?array $lingkup, string $audiens = 'Kepala Dinas'): array
    {
        $ev = app(EvaluasiService::class);
        $nilai = $ev->nilaiBrief($dari, $sampai, $lingkup);
        $lalu = $ev->nilaiBrief($dari->subWeek(), $dari->subWeek()->addDays(4), $lingkup);
        $ind = $ev->indikator($dari, $sampai, $lingkup);
        $kunci = self::INDIKATOR_HURUF[$h];
        $hari = collect(CarbonPeriod::create($dari, $sampai))->filter(fn ($t) => Jam::hariKerja($t))->values();

        $ringkasInd = fn (array $i, array $ks) => collect($ks)->mapWithKeys(fn ($k) => [$i[$k]['label'] => $i[$k]['pct'].'% ('.$i[$k]['a'].'/'.$i[$k]['b'].' '.$i[$k]['satuan'].')'])->all();

        return [
            'audiens' => $audiens,
            'lingkup' => $lingkup === null ? 'Seluruh kantor DPMPTSP' : 'Unit yang dipimpin '.$audiens,
            'periode' => [
                'dari' => $dari->toDateString(), 'sampai' => $sampai->toDateString(),
                'hari_kerja_terhitung' => $hari->count(),
                'catatan' => 'Minggu berjalan Senin s.d. hari ini; data hari ini masih sementara sampai batas laporan dan verifikasi.',
            ],
            'nilai' => [
                'huruf' => $h, 'nama' => $nilai[$h][0], 'moto' => EvaluasiService::NILAI[$h][1], 'skor' => $nilai[$h][1],
                'skor_minggu_lalu' => $lalu[$h][1],
                'komponen' => collect($nilai[$h][3])->map(fn ($c, $i) => $c + ['nilai_minggu_lalu' => $lalu[$h][3][$i]['nilai']])->all(),
                'rumus' => 'Skor = jumlah (nilai komponen × bobot). Nilai komponen dibatasi maksimal 100.',
            ],
            'semua_nilai_brief' => collect($nilai)->map(fn ($v, $k) => ['nama' => $v[0], 'skor' => $v[1], 'minggu_lalu' => $lalu[$k][1]])->all(),
            'indikator' => collect($kunci)->mapWithKeys(fn ($k) => [$ind[$k]['label'] => [
                'nilai' => $ind[$k]['pct'], 'pembilang' => $ind[$k]['a'], 'penyebut' => $ind[$k]['b'], 'satuan' => $ind[$k]['satuan'],
                'target' => $ind[$k]['target'], 'rumus' => $ind[$k]['rumus'],
            ]])->all(),
            'per_unit' => $this->bidang($lingkup)->map(fn ($u) => ['unit' => $u->nama] + $ringkasInd($ev->indikator($dari, $sampai, $u->jabIds), $kunci))->values()->all(),
            'per_hari' => $hari->map(fn ($t) => ['tanggal' => $t->toDateString(), 'hari' => $t->locale('id')->translatedFormat('l')] + collect($kunci)->mapWithKeys(fn ($k) => [EvaluasiService::INDIKATOR[$k][0] => $ev->indikator($t, $t, $lingkup)[$k]['pct'].'%'])->all())->all(),
            'fakta_tambahan' => $this->fakta($h, $dari, $sampai, $lingkup),
            'konteks' => [
                'pegawai_penerima_arahan' => $ev->penerima($lingkup)->count(),
                'pengajuan_bebas_tugas_disetujui_periode_ini' => $this->bebasTugas($dari, $sampai, $lingkup),
                'jam_batas' => [
                    'arahan_kepala_dinas_atau_otomatis' => Jam::teks('batas_kadis'), 'beri_tugas_eselon_iii' => Jam::teks('batas_eselon3'),
                    'beri_tugas_eselon_iv' => Jam::teks('batas_eselon4'), 'siap_semua_pegawai' => Jam::teks('buka_siap').'–'.Jam::teks('batas_siap'),
                    'laporan_staf' => Jam::teks('batas_laporan'), 'laporan_eselon_iv' => Jam::teks('batas_laporan_eselon4'),
                    'laporan_eselon_iii' => Jam::teks('batas_laporan_eselon3'), 'verifikasi' => Jam::teks('batas_verifikasi'),
                ],
                'batas_tanggap_instruksi_prioritas_menit' => Pengaturan::int('menit.tanggap_prioritas'),
                'arahan_dikirim_otomatis_periode_ini' => Arahan::whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])->where('otomatis', true)
                    ->when($lingkup !== null, fn ($q) => $q->whereIn('pengirim_jabatan_id', $lingkup))->count(),
            ],
        ];
    }

    /** Unit setingkat bidang (Sekretariat & bidang) dalam lingkup, beserta id jabatannya. */
    public function bidang(?array $lingkup): Collection
    {
        return Unit::whereIn('jenis', ['sekretariat', 'bidang'])->orderBy('urutan')->get()->map(function ($u) {
            $u->jabIds = Jabatan::whereIn('unit_id', $u->descendantIds())->pluck('id')->all();

            return $u;
        })->filter(fn ($u) => $u->jabIds && ($lingkup === null || array_intersect($u->jabIds, $lingkup)))
            ->map(function ($u) use ($lingkup) {
                $u->jabIds = $lingkup === null ? $u->jabIds : array_values(array_intersect($u->jabIds, $lingkup));

                return $u;
            })->values();
    }

    protected function fakta(string $h, CarbonInterface $dari, CarbonInterface $sampai, ?array $lingkup): array
    {
        $rentang = [$dari->toDateString(), $sampai->toDateString()];
        $ev = app(EvaluasiService::class);
        $tugas = fn () => Tugas::whereBetween('tanggal', $rentang)->when($lingkup !== null, fn ($q) => $q->whereIn('pic_jabatan_id', $lingkup));
        $rekap = fn () => $ev->rekapQuery($dari, $sampai, $lingkup)->toBase();
        $instruksi = fn () => InstruksiPrioritas::whereHas('arahan', fn ($q) => $q->whereBetween('tanggal', $rentang))
            ->when($lingkup !== null, fn ($q) => $q->whereIn('tujuan_jabatan_id', $lingkup));
        $sumber = fn () => $tugas()->toBase()->selectRaw('sumber, count(*) n, sum(case when status in (\'tuntas\',\'dialihkan\') then 1 else 0 end) tuntas')
            ->groupBy('sumber')->get()->mapWithKeys(fn ($r) => [(Tugas::SUMBER[$r->sumber][0] ?? $r->sumber) => ['tugas' => (int) $r->n, 'tuntas_atau_diteruskan' => (int) $r->tuntas]])->all();
        $arahanJenjang = function () use ($ev, $dari, $sampai, $lingkup) {
            $out = [];
            foreach (['Eselon III / JF Madya' => ['eselon3', 'jf_madya'], 'Eselon IV / Ketua Tim' => ['eselon4', 'jf_muda']] as $label => $jj) {
                $ids = Jabatan::whereIn('jenjang', $jj)->when($lingkup !== null, fn ($q) => $q->whereIn('id', $lingkup))->pluck('id')->all();
                [$a, $b] = $ids ? $ev->arahanTepat($dari, $sampai, $ids) : [0, 0];
                $out[$label] = ['tepat_waktu' => $a, 'seharusnya' => $b];
            }

            return $out;
        };
        $statusInstruksi = fn () => [
            'jumlah' => $instruksi()->count(),
            'ditanggapi_tepat_waktu' => $instruksi()->whereNotNull('ditanggapi_at')->whereColumn('ditanggapi_at', '<=', 'batas_tanggap_at')->count(),
            'ditanggapi_terlambat' => $instruksi()->whereNotNull('ditanggapi_at')->whereColumn('ditanggapi_at', '>', 'batas_tanggap_at')->count(),
            'belum_ditanggapi' => $instruksi()->whereNull('ditanggapi_at')->count(),
            'tuntas' => $instruksi()->where('status', 'tuntas')->count(),
        ];

        return match ($h) {
            'B' => (function () use ($rekap, $sumber) {
                $orang = $rekap()->selectRaw('user_id, sum(tugas_tuntas) t, sum(tugas_total) n')->groupBy('user_id')->get();
                $total = max(1, (int) $orang->sum('t'));
                $atas = $orang->sortByDesc('t')->take(max(1, (int) ceil($orang->count() * 0.12)));

                return [
                    'sebaran_tugas_tuntas_per_pegawai_selama_periode' => [
                        '0 tugas' => $orang->where('t', 0)->count(), '1–2 tugas' => $orang->whereBetween('t', [1, 2])->count(),
                        '3–4 tugas' => $orang->whereBetween('t', [3, 4])->count(), '5–7 tugas' => $orang->whereBetween('t', [5, 7])->count(),
                        '8+ tugas' => $orang->where('t', '>=', 8)->count(),
                    ],
                    'pegawai_tanpa_tugas_sama_sekali' => $orang->where('n', 0)->count(),
                    'porsi_tugas_tuntas_dipegang_12_persen_pegawai_teratas' => (int) round($atas->sum('t') * 100 / $total).'% oleh '.$atas->count().' pegawai',
                    'tugas_menurut_sumber' => $sumber(),
                ];
            })(),
            'R' => [
                'siap_sebelum_batas' => (int) $rekap()->where('siap_tepat', true)->count().' dari '.(int) $rekap()->where('siap', true)->count().' konfirmasi SIAP',
                'instruksi_prioritas' => $statusInstruksi(),
                'arahan_berjenjang_per_jenjang' => $arahanJenjang(),
            ],
            'I' => [
                'laporan' => ['jumlah' => (int) $rekap()->sum('laporan'), 'berbukti' => (int) $rekap()->sum('laporan_bukti')],
                'lokasi_saat_siap' => [
                    'dalam_radius_kantor' => $rekap()->where('siap', true)->where('lokasi', 'radius')->count(),
                    'dinas_luar_berizin' => $rekap()->where('siap', true)->where('lokasi', 'dinas')->count(),
                    'luar_area_tanpa_izin' => $rekap()->where('siap', true)->where('lokasi', 'luar')->count(),
                ],
                'tugas_belum_dilaporkan_di_akhir_periode' => $tugas()->where('status', 'baru')->count(),
                'laporan_dikembalikan_atasan' => $tugas()->where('status', 'dikembalikan')->count(),
            ],
            'E' => [
                'tugas_menurut_status' => $tugas()->toBase()->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')
                    ->mapWithKeys(fn ($n, $s) => [(Tugas::STATUS[$s] ?? $s) => (int) $n])->all(),
                'tugas_menurut_sumber' => $sumber(),
                'tugas_macet_dibawa_dari_hari_sebelumnya' => ['jumlah' => $tugas()->whereNotNull('dibawa_dari')->count(), 'sudah_selesai' => $tugas()->whereNotNull('dibawa_dari')->whereIn('status', ['tuntas', 'dilaporkan'])->count()],
                'laporan_dikembalikan_atasan' => $tugas()->where('status', 'dikembalikan')->count(),
            ],
            'F' => [
                'instruksi_prioritas' => $statusInstruksi(),
                'tugas_prioritas_kadis_menurut_status' => $tugas()->where('sumber', 'prioritas')->toBase()->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')
                    ->mapWithKeys(fn ($n, $s) => [(Tugas::STATUS[$s] ?? $s) => (int) $n])->all(),
                'arahan_berjenjang_per_jenjang' => $arahanJenjang(),
            ],
            default => [],
        };
    }

    protected function bebasTugas(CarbonInterface $dari, CarbonInterface $sampai, ?array $lingkup): int
    {
        return BebasTugas::disetujui()->beririsan($dari->toDateString(), $sampai->toDateString())
            ->when($lingkup !== null, fn ($q) => $q->whereHas('user', fn ($u) => $u->whereIn('jabatan_id', $lingkup)))->count();
    }

    // ---------------------------------------------------------------- prompt

    public const SKEMA = [
        'type' => 'object',
        'properties' => [
            'kesimpulan' => ['type' => 'string', 'description' => 'Kesimpulan 1–2 kalimat tentang kondisi nilai ini.'],
            'penyebab' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '2–4 penyebab utama, satu kalimat per butir.'],
            'upaya' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '3–5 langkah konkret pimpinan, urut dari yang paling berdampak.'],
        ],
        'required' => ['kesimpulan', 'penyebab', 'upaya'],
        'additionalProperties' => false,
    ];

    public function instruksiSistem(string $audiens): string
    {
        return <<<TXT
        Anda adalah analis kinerja organisasi yang membantu {$audiens} di Dinas Penanaman Modal dan Pelayanan Terpadu Satu Pintu (DPMPTSP) Kabupaten Bengkalis membaca hasil aplikasi BRIEF.

        BRIEF adalah aplikasi akuntabilitas kerja harian berjenjang. Setiap pagi Kepala Dinas mengirim arahan umum dan dapat memberi instruksi prioritas kepada pejabat tertentu (wajib ditanggapi dalam batas menit dan menjadi tugas yang dilaporkan). Bila Kepala Dinas belum mengirim arahan sampai jamnya, arahan umum otomatis terkirim. Eselon III lalu Eselon IV/Ketua Tim wajib memberi tugas (minimal arahan) sebelum batas jam masing-masing; bila lewat batas, arahan atasan diteruskan otomatis ke bawahan dan tercatat tidak tepat waktu. Semua pegawai menekan SIAP sesuai jadwal tanpa menunggu tugas (tercatat jam dan lokasi), mengerjakan tugas dari tupoksi, atasan, atau inisiatif sendiri, lalu melapor dengan bukti. Atasan memverifikasi laporan: diterima (tuntas) atau dikembalikan. Tugas yang belum selesai dibawa ke hari berikutnya (disebut tugas macet). Pegawai yang cuti/izin/sakit yang disetujui tidak dihitung.

        Lima nilai BRIEF (skor 0–100) dihitung dari komponen berbobot:
        - B Bersama: beban kerja merata 50% + tugas tuntas tepat waktu 50%.
        - R Responsif: konfirmasi SIAP 50% + instruksi prioritas ditanggapi tepat waktu 30% + arahan berjenjang tepat waktu 20%.
        - I Integratif: pegawai melapor 50% + laporan berbukti 30% + lokasi sesuai saat SIAP 20%.
        - E Efektif: tugas tuntas tepat waktu 70% + tugas macet terselesaikan 30%.
        - F Fokus: instruksi prioritas tuntas 60% + arahan berjenjang tepat waktu 40%.

        Tugas Anda: menganalisa SATU nilai berdasarkan data olahan yang diberikan, lalu mengisi:
        1. kesimpulan: 1–2 kalimat (paling banyak sekitar 45 kata) tentang kondisi nilai ini pada periode tersebut dan komponen mana yang paling menekan skor, dengan angka.
        2. penyebab: 2–4 penyebab utama, satu kalimat per butir. Dasarkan pada pola di data: komponen yang rendah dibanding target, unit yang tertinggal, hari yang menurun, perbandingan dengan minggu lalu, dan fakta tambahan. Penyebab yang tidak tampak langsung di data ditulis sebagai kemungkinan ("kemungkinan …"), bukan sebagai fakta.
        3. upaya: 3–5 langkah konkret yang dapat dilakukan {$audiens} dalam minggu ini, urut dari yang paling berdampak, satu kalimat perintah per butir (siapa, berbuat apa, kapan bila relevan). Utamakan langkah dalam kewenangan pimpinan dan fitur BRIEF: arahan pagi, instruksi prioritas, verifikasi laporan, teguran atau pembinaan, pengingat, dan pembagian tugas oleh atasan langsung.

        Ketentuan:
        - Bahasa Indonesia baku yang lugas, ringkas, dan mudah dipahami pejabat; hindari istilah statistik dan bahasa Inggris.
        - Pakai hanya angka yang ada di data. Jangan mengarang angka, nama orang, atau kejadian.
        - Sebut nama unit bila data menunjukkan unit tertentu tertinggal.
        - Bila data masih sedikit (misalnya baru satu hari kerja atau penyebut bernilai 0), nyatakan bahwa kesimpulan masih sementara.
        - Nilai komponen 100% dengan penyebut 0 berarti belum ada kejadian (misalnya tidak ada instruksi prioritas), bukan prestasi.
        - Jangan mengulang isi kesimpulan di penyebab atau upaya.
        TXT;
    }

    public function pesan(array $data): string
    {
        $h = $data['nilai']['huruf'] ?? '?';
        $nama = $data['nilai']['nama'] ?? '';

        return "Analisa nilai {$h} ({$nama}) berdasarkan data olahan BRIEF berikut.\n\n```json\n"
            .json_encode(collect($data)->except('audiens')->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ."\n```";
    }
}
