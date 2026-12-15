<?php

namespace App\Services;

use App\Enums\Jenjang;
use App\Models\Arahan;
use App\Models\AuditLog;
use App\Models\BebasTugas;
use App\Models\InstruksiPrioritas;
use App\Models\Jabatan;
use App\Models\Laporan;
use App\Models\Pengaturan;
use App\Models\PesanLangsung;
use App\Models\RekapHarian;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\User;
use App\Support\Jam;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Evaluasi harian (15.00), indikator dashboard, skor lima nilai BRIEF,
 * daftar tidak patuh dan funnel pembinaan.
 */
class EvaluasiService
{
    public const INDIKATOR = [
        'siap' => ['Konfirmasi SIAP', 'Pegawai SIAP ÷ penerima arahan', 'Tombol SIAP', 'pegawai'],
        'lapor' => ['Pegawai melapor', 'Pegawai dengan ≥ 1 laporan ÷ seluruh pegawai', 'Lapor Tugas', 'pegawai'],
        'tuntas' => ['Tugas tuntas tepat waktu', 'Tugas tuntas sebelum tenggat ÷ seluruh tugas', 'Status laporan vs tenggat', 'tugas'],
        'arahan' => ['Arahan berjenjang tepat waktu', 'Pejabat mengirim sebelum batasnya ÷ seluruh pejabat', 'Jam kirim arahan Eselon III dan IV', 'pejabat'],
        'lokasi' => ['Lokasi sesuai saat SIAP', '(Dalam radius + dinas luar) ÷ pegawai SIAP', 'Geotag dan radius', 'pegawai'],
        'merata' => ['Beban kerja merata', 'Pegawai dengan ≥ 1 tugas tuntas ÷ seluruh pegawai', 'Tugas tuntas per pegawai', 'pegawai'],
        'bukti' => ['Laporan berbukti', 'Laporan berlampiran ÷ seluruh laporan', 'Lampiran laporan', 'laporan'],
        'inisiatif' => ['Tugas inisiatif', 'Tugas inisiatif ÷ seluruh tugas', 'Tupoksi Saya', 'tugas'],
    ];

    /** Nilai BRIEF: nama dan moto tiap huruf. */
    public const NILAI = [
        'B' => ['Bersama', 'Satu kantor, satu tim'],
        'R' => ['Responsif', 'Cepat tanggap, tak menunggu disuruh dua kali'],
        'I' => ['Integratif', 'Kerja nyambung, data menyatu'],
        'E' => ['Efektif', 'Yang dihitung hasil, bukan kesibukan'],
        'F' => ['Fokus', 'Prioritas hari ini dikerjakan lebih dulu'],
    ];

    /** Pegawai penerima arahan (semua pegawai aktif berjabatan kecuali Kadis). */
    public function penerima(?array $jabatanIds = null): Collection
    {
        return User::query()->where('aktif', true)->whereNotNull('jabatan_id')
            ->whereHas('jabatan', fn ($q) => $q->where('jenjang', '!=', Jenjang::Kadis->value))
            ->when($jabatanIds !== null, fn ($q) => $q->whereIn('jabatan_id', $jabatanIds))
            ->with('jabatan.unit')->get();
    }

    /** Penerima arahan yang sedang bertugas (tidak bebas tugas) pada tanggal tertentu. */
    public function penerimaBertugas(?array $jabatanIds = null, ?CarbonInterface $tanggal = null): Collection
    {
        $bebas = BebasTugas::userIdsPada($tanggal);

        return $this->penerima($jabatanIds)->whereNotIn('id', $bebas)->values();
    }

    /**
     * Hitung (dan simpan) rekap per pegawai untuk satu tanggal.
     * Untuk hari ini dihitung sampai jam sekarang: kategori "belum SIAP"
     * baru berlaku setelah batas SIAP, "tidak melapor" setelah batas laporan.
     */
    public function hitungRekap(?CarbonInterface $tanggal = null): Collection
    {
        $tgl = Carbon::parse(($tanggal ?? now())->toDateString());
        $d = $tgl->toDateString();
        $isToday = $tgl->isToday();
        $lewatLapor = ! $isToday || now()->gte(Jam::batas('batas_laporan', $tgl));

        // Pegawai bebas tugas (cuti/izin/sakit disetujui) dikecualikan dari penilaian hari itu
        $bebas = BebasTugas::userIdsPada($d);
        if ($bebas->isNotEmpty()) {
            RekapHarian::where('tanggal', $d)->whereIn('user_id', $bebas)->delete();
        }
        $users = $this->penerima()->whereNotIn('id', $bebas)->values();
        $holder = $users->filter(fn ($u) => $u->jabatan->isPejabat())->mapWithKeys(fn ($u) => [$u->jabatan_id => $u->id]);

        $siaps = Siap::where('tanggal', $d)->get()->keyBy('user_id');

        // Eselon IV & staf: SIAP baru wajib setelah tugas pertama dari atasan; batasnya ikut jam tugas itu datang
        $pemicu = $this->pemicuSiap($d, $holder);

        // Tugas yang diteruskan ke bawahan terhitung sudah dikerjakan penerusnya (tepat waktu bila diteruskan sebelum tenggat)
        $tugas = Tugas::where('tanggal', $d)->where(fn ($q) => $q->aktif()->orWhere('status', 'dialihkan'))
            ->get(['id', 'pic_user_id', 'pic_jabatan_id', 'status', 'tepat_waktu', 'sumber']);
        $perUser = [];
        foreach ($tugas as $t) {
            $uid = $t->pic_user_id ?? ($holder[$t->pic_jabatan_id] ?? null);
            if (! $uid) {
                continue;
            }
            $perUser[$uid] ??= ['total' => 0, 'tuntas' => 0, 'tepat' => 0, 'inisiatif' => 0];
            $perUser[$uid]['total']++;
            if (in_array($t->status, ['tuntas', 'dilaporkan', 'dialihkan']) && $t->tepat_waktu !== null) {
                $perUser[$uid]['tuntas']++;
            }
            if ($t->tepat_waktu) {
                $perUser[$uid]['tepat']++;
            }
            if ($t->sumber === 'inisiatif') {
                $perUser[$uid]['inisiatif']++;
            }
        }

        $lap = Laporan::where('tanggal', $d)->select('user_id', DB::raw('count(*) as n'), DB::raw('sum(case when jumlah_bukti > 0 then 1 else 0 end) as b'))
            ->groupBy('user_id')->get()->keyBy('user_id');

        $rows = collect();
        foreach ($users as $u) {
            $s = $siaps[$u->id] ?? null;
            $wajib = ! Siap::perluTugas($u->jabatan) || isset($pemicu[$u->id]) || $s !== null;
            $batasSiap = Siap::batasUntuk($pemicu[$u->id] ?? null, $tgl);
            $lewatSiap = ! $isToday || now()->gte($batasSiap);
            $t = $perUser[$u->id] ?? ['total' => 0, 'tuntas' => 0, 'tepat' => 0, 'inisiatif' => 0];
            $nLap = (int) ($lap[$u->id]->n ?? 0);
            $nBukti = (int) ($lap[$u->id]->b ?? 0);
            $lokasi = $s ? $s->statusLokasi() : null;

            $kategori = null;
            if (! $s && $wajib && $lewatSiap) {
                $kategori = 'siap';
            } elseif ($s && $lokasi === 'luar' && $s->lat !== null) {
                $kategori = 'area';
            } elseif ($nLap === 0 && $lewatLapor && ! $u->jabatan->isPejabat()) {
                $kategori = 'lapor';
            }

            $skor = 0;
            if ($s) {
                $skor += $s->waktu->lte($batasSiap) ? 30 : 20;
            } elseif (! $wajib) {
                $skor += 30; // belum ada tugas dari atasan: SIAP tidak dapat dilakukan, tidak mengurangi skor
            }
            if ($nLap > 0) {
                $skor += 30;
            }
            $skor += $t['total'] ? (int) round(25 * $t['tuntas'] / $t['total']) : ($nLap > 0 ? 25 : 0);
            if ($nBukti > 0) {
                $skor += 15;
            }

            $rows->push([
                'tanggal' => $d,
                'user_id' => $u->id,
                'jabatan_id' => $u->jabatan_id,
                'unit_id' => $u->jabatan->unit_id,
                'siap' => (bool) $s,
                'siap_tepat' => $s ? $s->waktu->lte($batasSiap) : false,
                'siap_wajib' => $wajib,
                'lokasi' => $lokasi,
                'tugas_total' => $t['total'],
                'tugas_tuntas' => $t['tuntas'],
                'tugas_tepat' => $t['tepat'],
                'laporan' => $nLap,
                'laporan_bukti' => $nBukti,
                'inisiatif' => $t['inisiatif'],
                'patuh' => $kategori === null,
                'kategori' => $kategori,
                'skor' => min(100, $skor),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        foreach ($rows->chunk(200) as $chunk) {
            RekapHarian::upsert($chunk->all(), ['tanggal', 'user_id'], array_keys($chunk->first()));
        }

        return $rows;
    }

    /**
     * Jam tugas pertama dari atasan (pemicu SIAP) per pegawai pada suatu tanggal.
     *
     * @param  Collection|array  $holder  jabatan_id pejabat => user_id pemegangnya
     * @return array<int, CarbonInterface> user_id => created_at tugas pertama
     */
    public function pemicuSiap(string $tanggal, Collection|array $holder): array
    {
        $pemicu = [];
        foreach (Tugas::where('tanggal', $tanggal)->pemicuSiap()->get(['pic_user_id', 'pic_jabatan_id', 'created_at']) as $t) {
            $uid = $t->pic_user_id ?? ($holder[$t->pic_jabatan_id] ?? null);
            if ($uid && (! isset($pemicu[$uid]) || $t->created_at->lt($pemicu[$uid]))) {
                $pemicu[$uid] = $t->created_at;
            }
        }

        return $pemicu;
    }

    /** Pastikan rekap hari ini mutakhir (dipanggil saat dashboard dibuka). */
    public function segarkanHariIni(): void
    {
        if (Jam::hariKerja(now())) {
            $this->hitungRekap(now());
        }
    }

    public function rekapQuery(CarbonInterface $dari, CarbonInterface $sampai, ?array $jabatanIds)
    {
        return RekapHarian::whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])
            ->when($jabatanIds !== null, fn ($q) => $q->whereIn('jabatan_id', $jabatanIds));
    }

    /** @return array<string, array{a:int,b:int,pct:int,target:int,status:string,label:string,rumus:string,sumber:string,satuan:string}> */
    public function indikator(CarbonInterface $dari, CarbonInterface $sampai, ?array $jabatanIds = null): array
    {
        $r = $this->rekapQuery($dari, $sampai, $jabatanIds)->toBase()->selectRaw("
            count(*) as n,
            sum(case when siap then 1 else 0 end) as siap,
            sum(case when siap or siap_wajib then 1 else 0 end) as siap_wajib,
            sum(case when laporan > 0 then 1 else 0 end) as lapor,
            sum(tugas_total) as tugas, sum(tugas_tepat) as tepat,
            sum(case when siap and lokasi in ('radius','dinas') then 1 else 0 end) as lok,
            sum(case when tugas_tuntas > 0 then 1 else 0 end) as merata,
            sum(laporan) as lap, sum(laporan_bukti) as bukti, sum(inisiatif) as inis")->first();

        [$arA, $arB] = $this->arahanTepat($dari, $sampai, $jabatanIds);

        $raw = [
            'siap' => [(int) $r->siap, (int) $r->siap_wajib],
            'lapor' => [(int) $r->lapor, (int) $r->n],
            'tuntas' => [(int) $r->tepat, (int) $r->tugas],
            'arahan' => [$arA, $arB],
            'lokasi' => [(int) $r->lok, (int) $r->siap],
            'merata' => [(int) $r->merata, (int) $r->n],
            'bukti' => [(int) $r->bukti, (int) $r->lap],
            'inisiatif' => [(int) $r->inis, (int) $r->tugas],
        ];
        $out = [];
        foreach ($raw as $k => [$a, $b]) {
            $pct = $b > 0 ? (int) round($a * 100 / $b) : 0;
            $target = Pengaturan::int('target.'.$k);
            $out[$k] = [
                'a' => $a, 'b' => $b, 'pct' => $pct, 'target' => $target,
                'status' => $pct >= $target ? 'ok' : ($pct >= $target - 10 ? 'dekat' : 'jauh'),
                'label' => self::INDIKATOR[$k][0], 'rumus' => self::INDIKATOR[$k][1],
                'sumber' => self::INDIKATOR[$k][2], 'satuan' => self::INDIKATOR[$k][3],
            ];
        }

        return $out;
    }

    /**
     * Jumlah (tepat waktu, seharusnya) arahan pejabat jenjang III & IV dalam rentang.
     * Hari ketika pemegang jabatan bebas tugas (tanpa Plh) tidak dihitung.
     */
    public function arahanTepat(CarbonInterface $dari, CarbonInterface $sampai, ?array $jabatanIds = null): array
    {
        $pejabat = Jabatan::whereIn('jenjang', ['eselon3', 'jf_madya', 'eselon4', 'jf_muda'])->where('aktif', true)
            ->whereHas('pegawai', fn ($q) => $q->where('aktif', true))
            ->when($jabatanIds !== null, fn ($q) => $q->whereIn('id', $jabatanIds))
            ->with(['pegawai' => fn ($q) => $q->where('aktif', true)->select('id', 'jabatan_id')])->get(['id', 'plh_user_id']);
        $hariKerja = collect(CarbonPeriod::create($dari, min($sampai, now())))->filter(fn ($t) => Jam::hariKerja($t))
            ->map(fn ($t) => $t->toDateString())->values();

        // (jabatan, tanggal) ketika pemegangnya bebas tugas & tidak ada Plh -> dikecualikan
        $libur = [];
        $pemegang = $pejabat->filter(fn ($j) => ! $j->plh_user_id)->mapWithKeys(fn ($j) => [$j->pegawai->first()?->id => $j->id])->filter();
        if ($pemegang->isNotEmpty()) {
            foreach (BebasTugas::disetujui()->whereIn('user_id', $pemegang->keys())->beririsan($dari->toDateString(), $sampai->toDateString())->get() as $b) {
                foreach ($hariKerja as $d) {
                    if ($d >= $b->mulai->toDateString() && $d <= $b->sampai->toDateString()) {
                        $libur[$pemegang[$b->user_id].'|'.$d] = true;
                    }
                }
            }
        }

        $tepat = Arahan::whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])
            ->whereIn('pengirim_jabatan_id', $pejabat->pluck('id'))->where('terlambat', false)
            ->get(['pengirim_jabatan_id', 'tanggal'])
            ->reject(fn ($a) => isset($libur[$a->pengirim_jabatan_id.'|'.$a->tanggal->toDateString()]))->count();
        $seharusnya = $pejabat->count() * max(1, $hariKerja->count()) - count($libur);

        return [$tepat, max(0, $seharusnya)];
    }

    /** Skor lima nilai BRIEF (0–100). */
    public function nilaiBrief(CarbonInterface $dari, CarbonInterface $sampai, ?array $jabatanIds = null): array
    {
        $i = $this->indikator($dari, $sampai, $jabatanIds);
        $p = fn ($k) => min(100, $i[$k]['pct']);

        $instr = InstruksiPrioritas::whereHas('arahan', fn ($q) => $q->whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()]))
            ->when($jabatanIds !== null, fn ($q) => $q->whereIn('tujuan_jabatan_id', $jabatanIds));
        $nInstr = (clone $instr)->count();
        $tanggapTepat = $nInstr ? (int) round((clone $instr)->whereNotNull('ditanggapi_at')->whereColumn('ditanggapi_at', '<=', 'batas_tanggap_at')->count() * 100 / $nInstr) : 100;
        $instrTuntas = $nInstr ? (int) round((clone $instr)->where('status', 'tuntas')->count() * 100 / $nInstr) : 100;

        $dibawa = Tugas::whereBetween('tanggal', [$dari->toDateString(), $sampai->toDateString()])->whereNotNull('dibawa_dari')
            ->when($jabatanIds !== null, fn ($q) => $q->whereIn('pic_jabatan_id', $jabatanIds));
        $nDibawa = (clone $dibawa)->count();
        $macetSelesai = $nDibawa ? (int) round((clone $dibawa)->whereIn('status', ['tuntas', 'dilaporkan'])->count() * 100 / $nDibawa) : 100;

        $komp = [
            'B' => [['Beban kerja merata', 50, $p('merata')], ['Tugas tuntas tepat waktu (proksi lintas unit)', 50, $p('tuntas')]],
            'R' => [['Konfirmasi SIAP', 50, $p('siap')], ['Instruksi prioritas ditanggapi tepat waktu', 30, $tanggapTepat], ['Arahan berjenjang tepat waktu', 20, $p('arahan')]],
            'I' => [['Pegawai melapor tugas', 50, $p('lapor')], ['Laporan disertai bukti', 30, $p('bukti')], ['Lokasi sesuai saat SIAP', 20, $p('lokasi')]],
            'E' => [['Tugas tuntas tepat waktu', 70, $p('tuntas')], ['Tugas macet terselesaikan', 30, $macetSelesai]],
            'F' => [['Instruksi prioritas tuntas', 60, $instrTuntas], ['Arahan berjenjang tepat waktu', 40, $p('arahan')]],
        ];

        // [nama, skor, ringkasan komponen, [[komponen, bobot %, nilai %], ...]]
        $nilai = [];
        foreach ($komp as $h => $k) {
            $nilai[$h] = [
                self::NILAI[$h][0],
                (int) round(collect($k)->sum(fn ($c) => $c[2] * $c[1] / 100)),
                collect($k)->map(fn ($c) => $c[0].' '.$c[1].'%')->implode(' · '),
                array_map(fn ($c) => ['nama' => $c[0], 'bobot' => $c[1], 'nilai' => (int) $c[2]], $k),
            ];
        }

        return $nilai;
    }

    /** Unduhan CSV rekap per pegawai dalam rentang (bahan penilaian SKP). */
    public function eksporRekap(CarbonInterface $dari, CarbonInterface $sampai, ?array $jabatanIds = null): StreamedResponse
    {
        $rows = $this->rekapQuery($dari, $sampai, $jabatanIds)->with('user.jabatan.unit')->get()->groupBy('user_id');
        $nama = 'rekap-brief-'.$dari->format('Ymd').'-'.$sampai->format('Ymd').'.csv';
        AuditLog::catat('ekspor_rekap', null, ['dari' => $dari->toDateString(), 'sampai' => $sampai->toDateString(), 'lingkup' => $jabatanIds === null ? 'kantor' : count($jabatanIds).' jabatan']);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['NIP', 'Nama', 'Jabatan', 'Unit', 'Hari kerja', 'SIAP', 'SIAP tepat', 'Hari melapor', 'Tugas', 'Tugas tuntas', 'Tuntas tepat waktu', 'Laporan', 'Laporan berbukti', 'Inisiatif', 'Hari tidak patuh', 'Skor rata-rata']);
            foreach ($rows as $r) {
                $u = $r->first()->user;
                fputcsv($out, [$u->nip, $u->name, $u->jabatan?->nama, $u->jabatan?->unit?->nama, $r->count(), $r->where('siap', true)->count(), $r->where('siap_tepat', true)->count(),
                    $r->where('laporan', '>', 0)->count(), $r->sum('tugas_total'), $r->sum('tugas_tuntas'), $r->sum('tugas_tepat'), $r->sum('laporan'), $r->sum('laporan_bukti'),
                    $r->sum('inisiatif'), $r->where('patuh', false)->count(), round($r->avg('skor'))]);
            }
            fclose($out);
        }, $nama, ['Content-Type' => 'text/csv']);
    }

    /** Daftar pegawai tidak patuh untuk satu tanggal. */
    public function tidakPatuh(CarbonInterface $tanggal, ?array $jabatanIds = null): Collection
    {
        return RekapHarian::where('tanggal', $tanggal->toDateString())->where('patuh', false)
            ->when($jabatanIds !== null, fn ($q) => $q->whereIn('jabatan_id', $jabatanIds))
            ->with('user.jabatan.unit')->get();
    }

    /** Jumlah tidak patuh berturut/berulang dalam N hari terakhir per user. */
    public function hitungUlang(array $userIds, CarbonInterface $sampai, int $hari = 7): Collection
    {
        return RekapHarian::whereIn('user_id', $userIds)->where('patuh', false)
            ->whereBetween('tanggal', [$sampai->copy()->subDays($hari - 1)->toDateString(), $sampai->toDateString()])
            ->select('user_id', DB::raw('count(*) as n'))->groupBy('user_id')->pluck('n', 'user_id');
    }

    /** Tren indikator per hari (untuk mingguan) atau per minggu (untuk bulanan). */
    public function tren(string $k, array $rentang, ?array $jabatanIds = null): array
    {
        return collect($rentang)->map(fn ($r) => [
            'label' => $r[2],
            'v' => ($r[0]->lte(now())) ? $this->indikator($r[0], $r[1], $jabatanIds)[$k]['pct'] : null,
        ])->all();
    }

    /** Funnel pembinaan bulanan. */
    public function funnel(CarbonInterface $dari, CarbonInterface $sampai, ?array $jabatanIds = null): array
    {
        $q = $this->rekapQuery($dari, $sampai, $jabatanIds)->where('patuh', false);
        $per = (clone $q)->select('user_id', DB::raw('count(*) as n'))->groupBy('user_id')->pluck('n', 'user_id');
        $per = $per->filter(fn ($n) => $n >= Pengaturan::int('aturan.ulang_teguran'));
        $masuk = $per->count();
        $berulang = $per->filter(fn ($n) => $n >= Pengaturan::int('aturan.ulang_dialog'))->count();
        // kembali patuh = tidak patuh di rentang, tetapi 5 hari kerja terakhir patuh semua
        $akhir = RekapHarian::whereIn('user_id', $per->keys())->where('tanggal', '>=', $sampai->copy()->subDays(7)->toDateString())
            ->where('tanggal', '<=', $sampai->toDateString())
            ->select('user_id', DB::raw('sum(case when patuh then 0 else 1 end) as x'))->groupBy('user_id')->pluck('x', 'user_id');
        $pulih = $akhir->filter(fn ($x) => (int) $x === 0)->count();
        $dialog = PesanLangsung::where('jenis', 'dialog')->whereBetween('created_at', [$dari->copy()->startOfDay(), $sampai->copy()->endOfDay()])->count();

        return [
            ['Masuk pembinaan', $masuk],
            ['Kembali patuh', $pulih],
            ['Berulang ≥ '.Pengaturan::int('aturan.ulang_dialog').'×', $berulang],
            ['Naik ke dialog kinerja', $dialog],
        ];
    }

    /** Skor 30 hari & tren 4 minggu seorang pegawai. */
    public function profil(User $user): array
    {
        $rows = RekapHarian::where('user_id', $user->id)->where('tanggal', '>=', now()->subDays(30)->toDateString())->orderBy('tanggal')->get();
        $minggu = [];
        for ($w = 3; $w >= 0; $w--) {
            $a = now()->startOfWeek()->subWeeks($w);
            $b = $a->copy()->endOfWeek();
            $sub = $rows->filter(fn ($r) => $r->tanggal->between($a, $b));
            $minggu[] = ['l' => 'M'.(4 - $w), 'v' => $sub->count() ? (int) round($sub->avg('skor')) : null];
        }

        return [
            'skor' => $rows->count() ? (int) round($rows->avg('skor')) : 0,
            'tidak_patuh' => $rows->where('patuh', false)->count(),
            'hari' => $rows->count(),
            'minggu' => $minggu,
            'siap' => $rows->where('siap', true)->count(),
            'lapor' => $rows->where('laporan', '>', 0)->count(),
            'tugas' => $rows->sum('tugas_total'),
            'tuntas' => $rows->sum('tugas_tuntas'),
        ];
    }

    /** Kalimat analisis otomatis yang menyertakan dasar datanya. */
    public function analisisPegawai(array $p): string
    {
        $v = array_values(array_filter(array_column($p['minggu'], 'v'), fn ($x) => $x !== null));
        if (count($v) < 2) {
            return 'Data belum cukup untuk melihat tren (dihitung dari '.$p['hari'].' hari kerja).';
        }
        $delta = end($v) - $v[0];
        $arah = $delta > 3 ? 'membaik '.$delta.' poin' : ($delta < -3 ? 'menurun '.abs($delta).' poin' : 'stabil');
        $teks = 'Dalam '.count($v).' minggu terakhir skor '.$arah.'. ';
        $teks .= 'SIAP '.$p['siap'].' dari '.$p['hari'].' hari, melapor '.$p['lapor'].' hari, menuntaskan '.$p['tuntas'].' dari '.$p['tugas'].' tugas. ';
        if ($p['tidak_patuh'] >= 3) {
            $teks .= 'Tidak patuh '.$p['tidak_patuh'].'× dalam 30 hari: pertimbangkan dialog kinerja dengan atasan langsung.';
        } elseif ($p['tugas'] > 0 && $p['tugas'] / max(1, $p['hari']) >= 6) {
            $teks .= 'Beban tugas tinggi (rata-rata '.round($p['tugas'] / max(1, $p['hari']), 1).'/hari): ratakan agar tidak bergantung pada satu orang.';
        } elseif ($p['tidak_patuh'] === 0) {
            $teks .= 'Konsisten patuh.';
        }

        return $teks;
    }
}
