<?php

use App\Models\AnalisaBrief;
use App\Models\Jabatan;
use App\Models\RekapHarian;
use App\Models\Siap;
use App\Models\Tugas;
use App\Models\Unit;
use App\Services\AnalisaBriefService;
use App\Services\EvaluasiService;
use App\Support\Akses;
use App\Support\Jam;
use Carbon\CarbonInterface;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Dashboard Akuntabilitas')] class extends Component {
    #[Url]
    public string $tab = 'harian';
    public ?string $detail = null;
    public bool $sheet = false;
    /** Huruf Nilai BRIEF yang sedang dibuka (B, R, I, E, F). */
    #[Url(as: 'nilai', history: true)]
    public ?string $huruf = null;

    public function mount(): void
    {
        app(EvaluasiService::class)->segarkanHariIni();
    }

    protected function svc(): EvaluasiService
    {
        return app(EvaluasiService::class);
    }

    #[Computed]
    public function lingkup(): ?array
    {
        return Akses::lingkupJabatanIds();
    }

    /** Hari kerja terakhir (hari ini bila hari kerja). */
    #[Computed]
    public function hari(): CarbonInterface
    {
        $d = today();
        while ($d->isWeekend()) {
            $d = $d->subDay();
        }

        return $d;
    }

    #[Computed]
    public function indikatorHari(): array
    {
        return $this->svc()->indikator($this->hari, $this->hari, $this->lingkup);
    }

    #[Computed]
    public function rekapHari()
    {
        return RekapHarian::where('tanggal', $this->hari->toDateString())
            ->when($this->lingkup !== null, fn ($q) => $q->whereIn('jabatan_id', $this->lingkup))->with('user.jabatan.unit')->get();
    }

    #[Computed]
    public function bidang()
    {
        return Unit::whereIn('jenis', ['sekretariat', 'bidang'])->orderBy('urutan')->get()->map(function ($u) {
            $u->jabIds = Jabatan::whereIn('unit_id', $u->descendantIds())->pluck('id')->all();

            return $u;
        })->filter(fn ($u) => $this->lingkup === null || array_intersect($u->jabIds, $this->lingkup));
    }

    public function buka(string $k): void
    {
        $this->detail = $k;
        $this->sheet = true;
    }

    /** Nilai BRIEF minggu berjalan (Senin s.d. hari kerja terakhir). */
    #[Computed]
    public function nilaiMinggu(): array
    {
        return $this->svc()->nilaiBrief($this->hari->startOfWeek(), $this->hari, $this->lingkup);
    }

    /** Analisa AI minggu ini per huruf (lingkup pengguna). */
    #[Computed]
    public function analisaMinggu()
    {
        return AnalisaBrief::where('minggu', $this->hari->startOfWeek()->toDateString())
            ->where('lingkup', AnalisaBrief::kunciLingkup($this->lingkup, Akses::jabatan()?->id))->get()->keyBy('huruf');
    }

    public function bukaNilai(string $h): void
    {
        $this->huruf = isset(EvaluasiService::NILAI[$h]) ? $h : null;
        $this->sheet = false;
        $this->js('window.scrollTo({ top: 0 })');
    }

    public function analisaAi(AnalisaBriefService $svc): void
    {
        if (! isset(EvaluasiService::NILAI[$this->huruf ?? ''])) {
            return;
        }
        if (! AnalisaBriefService::aktif()) {
            Flux::toast(variant: 'warning', text: 'Analisa AI belum diaktifkan. Hubungi Super Admin.');

            return;
        }
        $svc->minta($this->huruf, $this->hari, $this->lingkup, Akses::jabatan(), auth()->user());
        unset($this->analisaMinggu);
    }

    /** Dipanggil berkala selama analisa berjalan. */
    public function pantauAnalisa(): void
    {
        unset($this->analisaMinggu);
    }

    /** Tandai hasil analisa sebagai agenda arahan Kepala Dinas pada hari kerja berikutnya (atau batalkan). */
    public function jadikanAgenda(): void
    {
        $a = $this->analisaMinggu[$this->huruf ?? ''] ?? null;
        if (! $a?->punyaHasil() || ! Akses::boleh('arahan-kadis') || $this->lingkup !== null) {
            return;
        }
        if ($a->agenda_tanggal?->gte(today())) {
            $a->update(['agenda_tanggal' => null]);
            Flux::toast(text: 'Dihapus dari agenda arahan.');
        } else {
            $besok = today()->addDay();
            while (! Jam::hariKerja($besok)) {
                $besok = $besok->addDay();
            }
            $a->update(['agenda_tanggal' => $besok->toDateString()]);
            Flux::toast(variant: 'success', text: 'Masuk agenda arahan '.$besok->locale('id')->translatedFormat('l, j F').'. Upaya ini muncul di halaman Arahan.');
        }
        unset($this->analisaMinggu);
    }

    protected function periode(): array
    {
        if ($this->tab === 'mingguan') {
            $a = today()->startOfWeek();

            return [$a, $a->endOfWeek()->min(today()), $a->subWeek(), $a->subDay(), 'Minggu ini', 'Minggu lalu'];
        }
        $a = today()->startOfMonth();

        return [$a, today(), $a->subMonth(), $a->subDay(), today()->translatedFormat('F'), $a->subMonth()->translatedFormat('F')];
    }

    #[Computed]
    public function periodeData(): array
    {
        [$a, $b, $pa, $pb, $la, $lb] = $this->periode();
        $now = $this->svc()->indikator($a, $b, $this->lingkup);
        $prev = $this->svc()->indikator($pa, $pb, $this->lingkup);
        if ($this->tab === 'mingguan') {
            $rentang = [];
            for ($i = 0; $i < 5; $i++) {
                $d = $a->addDays($i);
                $rentang[] = [$d, $d, $d->translatedFormat('D')];
            }
        } else {
            $rentang = [];
            for ($w = 3; $w >= 0; $w--) {
                $s = today()->startOfWeek()->subWeeks($w);
                $rentang[] = [$s, $s->endOfWeek(), 'M'.(4 - $w)];
            }
        }
        $tren = [];
        foreach (['siap', 'lapor', 'tuntas', 'arahan'] as $k) {
            $tren[$k] = $this->svc()->tren($k, $rentang, $this->lingkup);
        }

        return [
            'la' => $la, 'lb' => $lb, 'now' => $now, 'prev' => $prev, 'tren' => $tren,
            'funnel' => $this->svc()->funnel($a, $b, $this->lingkup),
            'nilai' => $this->svc()->nilaiBrief($a, $b, $this->lingkup),
            'hari' => RekapHarian::whereBetween('tanggal', [$a->toDateString(), $b->toDateString()])->distinct('tanggal')->count('tanggal'),
            'pegawai' => $this->svc()->penerima($this->lingkup)->count(),
            'tugas' => Tugas::whereBetween('tanggal', [$a->toDateString(), $b->toDateString()])->aktif()->count(),
        ];
    }

    /** Rincian indikator per bidang untuk lembar sumber data. */
    #[Computed]
    public function rincian(): array
    {
        if (! $this->detail) {
            return [];
        }
        [$a, $b] = $this->tab === 'harian' ? [$this->hari, $this->hari] : array_slice($this->periode(), 0, 2);

        return $this->bidang->map(fn ($u) => [$u->singkatan ?? $u->nama, $this->svc()->indikator($a, $b, $u->jabIds)[$this->detail]])->values()->all();
    }

    public function ekspor()
    {
        [$a, $b] = array_slice($this->periode(), 0, 2);

        return $this->svc()->eksporRekap($a, $b, $this->lingkup);
    }
}; ?>

@php
    $ind = $huruf ? [] : $this->indikatorHari;
    $rek = $huruf ? collect() : $this->rekapHari;
    $met = collect($ind)->where('status', 'ok')->count();
    $tp = $rek->where('patuh', false);
    $warna = ['ok' => 'text-green-800', 'dekat' => 'text-gold-800', 'jauh' => 'text-red-700'];
    $statusTeks = ['ok' => 'Tercapai', 'dekat' => 'Sedikit di bawah', 'jauh' => 'Jauh di bawah'];
@endphp
<div>
@if ($huruf)
    @php
        [$namaN, $skorN, , $kompN] = $this->nilaiMinggu[$huruf];
        $an = $this->analisaMinggu[$huruf] ?? null;
        $aiAktif = \App\Services\AnalisaBriefService::aktif();
        $proses = (bool) $an?->sedangProses();
        $ring = $skorN >= 80 ? '#3FAE78' : ($skorN >= 70 ? '#D19C2D' : '#E0574F');
        $diAgenda = (bool) $an?->agenda_tanggal?->gte(today());
        $kadaluarsa = $an?->punyaHasil() && $an->sampai && $an->sampai->lt($this->hari);
        $lalu = $an?->data['nilai']['skor_minggu_lalu'] ?? null;
        $pemimpin = $this->lingkup === null ? 'Kepala Dinas' : 'Anda';
        $model = \App\Services\AnalisaBriefService::MODEL[collect(array_keys(\App\Services\AnalisaBriefService::MODEL))->first(fn ($k) => str_starts_with((string) $an?->model, $k)) ?? ''][0] ?? $an?->model;
    @endphp
    <x-brief.hero :kicker="'Nilai BRIEF · '.$this->hari->startOfWeek()->locale('id')->translatedFormat('j M').' – '.$this->hari->locale('id')->translatedFormat('j M Y')" :title="'Nilai '.$huruf.' · '.$namaN" :back="route('dashboard')">
        <div class="flex items-center gap-4">
            <div class="relative size-[84px] shrink-0 rounded-full" style="background: conic-gradient({{ $ring }} {{ $skorN * 3.6 }}deg, rgba(255,255,255,.16) 0)" role="img" aria-label="Skor {{ $namaN }} {{ $skorN }}">
                <div class="absolute inset-3 flex items-center justify-center rounded-full bg-navy-900"><span class="text-xl font-extrabold">{{ $skorN }}</span></div>
            </div>
            <div class="flex min-w-0 flex-col gap-1">
                <span class="text-sm text-navy-100">{{ \App\Services\EvaluasiService::NILAI[$huruf][1] }}</span>
                @if ($lalu !== null)
                    <span class="text-xs text-navy-200">Minggu lalu {{ $lalu }} · <b class="{{ $skorN >= $lalu ? 'text-green-100' : 'text-gold-500' }}">{{ $skorN >= $lalu ? '+' : '' }}{{ $skorN - $lalu }}</b></span>
                @endif
                <div class="flex gap-1.5 pt-1" role="group" aria-label="Pindah nilai">
                    @foreach ($this->nilaiMinggu as $h => [$nm, $sk])
                        <button type="button" wire:click="bukaNilai('{{ $h }}')" aria-label="{{ $nm }} {{ $sk }}" @class(['size-8 rounded-lg text-sm font-extrabold', 'bg-gold-500 text-navy-900' => $h === $huruf, 'bg-navy-700 text-gold-500 hover:bg-navy-500' => $h !== $huruf])>{{ $h }}</button>
                    @endforeach
                </div>
            </div>
        </div>
    </x-brief.hero>

    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-col gap-3" data-test="dari-mana-skor">
                <h2 class="b-h2">Dari mana skor ini</h2>
                @foreach ($kompN as $c)
                    <div class="flex flex-col gap-1.5">
                        <div class="flex justify-between gap-2 text-[13px]"><span class="font-semibold">{{ $c['nama'] }}</span><b class="whitespace-nowrap">{{ $c['nilai'] }}% · bobot {{ $c['bobot'] }}%</b></div>
                        <x-brief.bar :pct="$c['nilai']" color="bg-navy-700" />
                    </div>
                @endforeach
                <span class="text-xs leading-relaxed text-muted">Skor = jumlah (nilai komponen × bobot), Senin s.d. {{ $this->hari->locale('id')->translatedFormat('l') }}. Data dari laporan, SIAP, instruksi, dan geotag di BRIEF.</span>
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5" @if ($proses) wire:poll.3s="pantauAnalisa" @endif data-test="analisa-ai">
            <section class="flex flex-wrap items-center gap-3 rounded-2xl border border-line bg-white p-3.5">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-gold-50 text-gold-800">
                    <flux:icon name="sparkles" @class(['size-5', 'animate-pulse' => $proses]) />
                </span>
                <div class="flex min-w-48 flex-1 flex-col">
                    @if ($proses)
                        <span class="text-sm font-bold">Claude sedang menganalisa data…</span>
                        <span class="text-xs text-muted">Biasanya 20–90 detik. Halaman ini diperbarui otomatis.</span>
                    @elseif ($an?->punyaHasil())
                        <span class="text-sm font-bold">Analisa AI · {{ $model }}</span>
                        <span class="text-xs text-muted">{{ $an->selesai_at?->locale('id')->diffForHumans() }} · data s.d. {{ $an->sampai?->locale('id')->translatedFormat('l, j M') }}@if ($an->peminta) · diminta {{ $an->peminta->name }}@endif</span>
                    @elseif (! $aiAktif)
                        <span class="text-sm font-bold">Analisa AI belum aktif</span>
                        <span class="text-xs text-muted">Super Admin dapat mengaktifkannya di Master Data → Analisa AI.</span>
                    @else
                        <span class="text-sm font-bold">Belum dianalisa</span>
                        <span class="text-xs text-muted">Claude membaca data olahan nilai ini (tanpa nama pegawai), lalu menyusun kesimpulan, penyebab, dan upaya.</span>
                    @endif
                </div>
                @if ($aiAktif && ! $proses)
                    <button type="button" wire:click="analisaAi" wire:loading.attr="disabled" wire:target="analisaAi" class="b-btn-primary min-h-10 w-full px-4 text-sm sm:w-auto">
                        <span wire:loading.remove wire:target="analisaAi">{{ $an?->punyaHasil() ? 'Analisa ulang' : 'Analisa dengan AI' }}</span><span wire:loading wire:target="analisaAi">Menyiapkan data…</span>
                    </button>
                @endif
            </section>

            @if ($an?->status === 'gagal' && ! $proses)
                <div class="rounded-2xl border border-red-200 bg-red-50 p-3.5 text-[13px] text-red-700"><b>Analisa gagal.</b> {{ $an->galat }}</div>
            @elseif ($kadaluarsa && ! $proses)
                <div class="rounded-2xl border border-gold-200 bg-gold-50 p-3.5 text-[13px] text-gold-800">Data sudah bertambah sejak analisa terakhir. Tekan <b>Analisa ulang</b> untuk memperbarui.</div>
            @endif

            <section class="flex flex-col gap-1.5 rounded-2xl bg-navy-900 p-4 text-white">
                <span class="b-kicker text-gold-500">Kesimpulan</span>
                @if ($an?->punyaHasil())
                    <p class="text-sm leading-relaxed">{{ $an->kesimpulan }}</p>
                @elseif ($proses)
                    <div class="flex flex-col gap-2 py-1"><div class="h-3 w-full animate-pulse rounded bg-navy-700"></div><div class="h-3 w-2/3 animate-pulse rounded bg-navy-700"></div></div>
                @else
                    <p class="text-sm text-navy-200">Belum ada. {{ $aiAktif ? 'Tekan Analisa dengan AI.' : 'Analisa AI belum diaktifkan.' }}</p>
                @endif
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2 text-red-700">Penyebab utama</h2>
                @forelse ($an?->punyaHasil() ? $an->penyebab : [] as $t)
                    <div class="flex items-start gap-2.5 text-[13px] leading-relaxed"><span class="mt-2 size-1.5 shrink-0 rounded-full bg-red-700"></span><span>{{ $t }}</span></div>
                @empty
                    <span class="text-[13px] text-muted">{{ $proses ? 'Menunggu hasil analisa…' : 'Diisi oleh analisa AI.' }}</span>
                @endforelse
            </section>

            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2 text-green-800">Upaya yang perlu {{ $pemimpin }} lakukan</h2>
                @forelse ($an?->punyaHasil() ? $an->upaya : [] as $i => $t)
                    <div class="flex items-start gap-2.5 text-[13px] leading-relaxed"><span class="flex size-[22px] shrink-0 items-center justify-center rounded-md bg-green-100 text-xs font-extrabold text-green-800">{{ $i + 1 }}</span><span>{{ $t }}</span></div>
                @empty
                    <span class="text-[13px] text-muted">{{ $proses ? 'Menunggu hasil analisa…' : 'Diisi oleh analisa AI.' }}</span>
                @endforelse
            </section>

            <span class="text-[11px] leading-relaxed text-muted">Hasil analisa AI adalah bahan pertimbangan; periksa kembali dengan data sebelum dijadikan arahan.</span>

            @if (\App\Support\Akses::boleh('arahan-kadis') && $this->lingkup === null)
                <button type="button" wire:click="jadikanAgenda" @disabled(! $an?->punyaHasil()) @class(['b-btn min-h-12 text-white disabled:opacity-50', 'bg-green-800' => $diAgenda, 'bg-green-600 hover:bg-green-800' => ! $diAgenda])>
                    {{ $diAgenda ? 'Masuk agenda arahan '.$an->agenda_tanggal->locale('id')->translatedFormat('l').' ✓' : 'Jadikan agenda arahan besok' }}
                </button>
            @endif
            <a href="{{ route('dashboard') }}" wire:navigate class="b-btn-outline min-h-12">Kembali ke Dashboard</a>
        </div>
    </x-brief.page>
@else
    <x-brief.hero :kicker="\App\Support\Jam::tanggal($this->hari).' · '.now()->format('H.i').($this->lingkup !== null ? ' · lingkup '.\App\Support\Akses::jabatan()->nama : '')" title="Dashboard Akuntabilitas">
        <span class="text-xs text-navy-200">Ketuk grafik atau angka untuk melihat sumber datanya</span>
        <x-brief.tabs :tabs="['harian' => 'Harian', 'mingguan' => 'Mingguan', 'bulanan' => 'Bulanan']" :active="$tab" />
    </x-brief.hero>

    <x-brief.page>
    @if ($tab === 'harian')
        @php [$arA, $arB] = app(\App\Services\EvaluasiService::class)->arahanTepat($this->hari, $this->hari, $this->lingkup); @endphp
        <a href="{{ \App\Support\Akses::boleh('kepatuhan') ? route('kepatuhan') : '#' }}" wire:navigate class="flex items-center gap-3 rounded-2xl border-l-4 border-gold-500 bg-white p-4">
            <flux:icon name="clock" class="size-6 text-gold-700" />
            <div class="flex flex-col"><span class="text-sm font-bold">Arahan berjenjang: {{ $arA }} dari {{ $arB }} tepat waktu</span>
                <span class="text-xs text-muted">Eselon III ≤ {{ \App\Support\Jam::teks('batas_eselon3') }} · Eselon IV ≤ {{ \App\Support\Jam::teks('batas_eselon4') }} · tegur atau arahkan</span></div>
            <flux:icon name="chevron-right" class="ms-auto size-4 text-muted" />
        </a>

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-5">
            <button wire:click="buka('siap')" class="b-card flex flex-col gap-1 text-left">
                <span class="text-xs font-semibold text-muted">Konfirmasi SIAP</span>
                <span class="text-2xl font-extrabold">{{ $ind['siap']['a'] }}<span class="text-sm font-semibold text-muted"> / {{ $ind['siap']['b'] }}</span></span>
                <span class="text-xs font-semibold {{ $warna[$ind['siap']['status']] }}">{{ $ind['siap']['pct'] }}% · lihat sumber</span>
            </button>
            <button wire:click="buka('lapor')" class="b-card flex flex-col gap-1 text-left">
                <span class="text-xs font-semibold text-muted">Sudah melapor</span>
                <span class="text-2xl font-extrabold">{{ $ind['lapor']['a'] }}<span class="text-sm font-semibold text-muted"> orang</span></span>
                <span class="text-xs font-semibold text-muted">{{ $rek->sum('tugas_tuntas') }} tugas tuntas · lihat sumber</span>
            </button>
            <a href="{{ \App\Support\Akses::boleh('pembinaan') ? route('pembinaan') : route('pegawai', ['f' => 'perhatian']) }}" wire:navigate class="b-card flex flex-col gap-1 border-red-200">
                <span class="text-xs font-semibold text-muted">Tidak patuh</span>
                <span class="text-2xl font-extrabold text-red-700">{{ $tp->count() }}<span class="text-sm font-semibold text-muted"> orang</span></span>
                <span class="text-xs font-semibold text-red-700">{{ now()->gte(\App\Support\Jam::batas('batas_verifikasi')) ? 'Hasil evaluasi '.\App\Support\Jam::teks('batas_verifikasi') : 'Sementara s.d. '.now()->format('H.i') }} · buka</span>
            </a>
            <button wire:click="buka('inisiatif')" class="b-card flex flex-col gap-1 text-left">
                <span class="text-xs font-semibold text-muted">Tugas inisiatif</span>
                <span class="text-2xl font-extrabold">{{ $ind['inisiatif']['a'] }}</span>
                <span class="text-xs font-semibold text-muted">dari {{ $ind['inisiatif']['b'] }} tugas</span>
            </button>
        </div>

        <section class="b-card flex flex-col gap-3">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="b-h2">Evaluasi kinerja kantor</h2>
                <span class="text-xs text-muted"><b class="text-ink">{{ $met }} dari 8 indikator</b> mencapai target</span>
            </div>
            <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                @foreach ($ind as $k => $d)
                    <button wire:click="buka('{{ $k }}')" class="flex flex-col items-center gap-2 rounded-xl border border-line p-3 text-center hover:border-navy-300">
                        <x-brief.donut :pct="$d['pct']" :status="$d['status']" />
                        <span class="text-xs font-bold leading-tight">{{ $d['label'] }}</span>
                        <span class="text-[11px] text-muted">{{ $d['a'] }}/{{ $d['b'] }} {{ $d['satuan'] }} · target {{ $d['target'] }}%</span>
                        <span class="text-[11px] font-bold {{ $warna[$d['status']] }}">{{ $statusTeks[$d['status']] }}</span>
                    </button>
                @endforeach
            </div>
        </section>

        <div class="grid gap-3 lg:grid-cols-2 lg:gap-5">
            @php
                $lok = ['radius' => $rek->where('lokasi', 'radius')->count(), 'dinas' => $rek->where('lokasi', 'dinas')->count(), 'luar' => $rek->where('lokasi', 'luar')->count(), 'belum' => $rek->where('siap', false)->where('siap_wajib', true)->count()];
                $tot = max(1, array_sum($lok));
            @endphp
            <a href="{{ \App\Support\Akses::boleh('peta') ? route('peta') : '#' }}" wire:navigate class="b-card flex flex-col gap-3">
                <div class="flex justify-between"><h2 class="b-h2">Posisi saat SIAP dan melapor</h2><span class="text-xs text-muted">{{ $rek->count() }} orang · lihat peta</span></div>
                <div class="flex h-4 overflow-hidden rounded-full">
                    <span class="bg-green-600" style="width: {{ $lok['radius'] * 100 / $tot }}%"></span><span class="bg-navy-700" style="width: {{ $lok['dinas'] * 100 / $tot }}%"></span>
                    <span class="bg-red-700" style="width: {{ $lok['luar'] * 100 / $tot }}%"></span><span class="bg-line" style="width: {{ $lok['belum'] * 100 / $tot }}%"></span>
                </div>
                <div class="grid grid-cols-2 gap-1.5 text-xs">
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-green-600"></span>Di kantor / MPP <b>{{ $lok['radius'] }}</b></span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-navy-700"></span>Dinas luar <b>{{ $lok['dinas'] }}</b></span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-red-700"></span>Luar area, tanpa izin <b>{{ $lok['luar'] }}</b></span>
                    <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full bg-line"></span>Belum SIAP <b>{{ $lok['belum'] }}</b></span>
                </div>
            </a>

            @php
                $buckets = [['0 tugas', fn ($n) => $n === 0, 'bg-gold-500'], ['1–2 tugas', fn ($n) => $n >= 1 && $n <= 2, 'bg-green-600'], ['3–4 tugas', fn ($n) => $n >= 3 && $n <= 4, 'bg-green-600'], ['5–7 tugas', fn ($n) => $n >= 5 && $n <= 7, 'bg-green-600'], ['8+ tugas', fn ($n) => $n >= 8, 'bg-navy-700']];
                $bk = collect($buckets)->map(fn ($b) => [$b[0], $rek->filter(fn ($r) => $b[1]($r->tugas_tuntas))->count(), $b[2]]);
                $bmax = max(1, $bk->max(1));
                $top = $rek->sortByDesc('tugas_tuntas')->take(max(1, (int) round($rek->count() * 0.12)));
                $share = $rek->sum('tugas_tuntas') ? round($top->sum('tugas_tuntas') * 100 / $rek->sum('tugas_tuntas')) : 0;
            @endphp
            <button wire:click="buka('merata')" class="b-card flex flex-col gap-2 text-left">
                <h2 class="b-h2">Peta beban kerja</h2>
                <span class="text-[13px]"><b>{{ $top->count() }} pegawai memegang {{ $share }}% tugas tuntas</b>, sementara {{ $bk[0][1] }} pegawai belum menuntaskan satu tugas pun.</span>
                @foreach ($bk as [$l, $n, $c])
                    <div class="grid grid-cols-[4.5rem_1fr_2rem] items-center gap-2 text-xs"><span class="text-muted">{{ $l }}</span><x-brief.bar :pct="$n * 100 / $bmax" :color="$c" h="h-3" /><b class="text-right">{{ $n }}</b></div>
                @endforeach
                <span class="text-[11px] text-muted">Jumlah pegawai menurut tugas tuntas per orang · lihat sumber</span>
            </button>
        </div>

        <div class="grid gap-3 lg:grid-cols-2 lg:gap-5">
            <section class="b-card flex flex-col gap-2.5">
                <div class="flex justify-between"><h2 class="b-h2">Tidak patuh {{ now()->gte(\App\Support\Jam::batas('batas_verifikasi')) ? 'sampai '.\App\Support\Jam::teks('batas_verifikasi') : 'sementara' }}</h2><span class="text-xs font-bold text-red-700">{{ $tp->count() }} orang</span></div>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($tp->groupBy(fn ($r) => $r->user->jabatan->unit->bidang()->singkatan) as $u => $g)
                        <span class="b-chip bg-surface text-ink">{{ $u }} · <b>{{ $g->count() }}</b></span>
                    @endforeach
                </div>
                @php $ulang = app(\App\Services\EvaluasiService::class)->hitungUlang($tp->pluck('user_id')->all(), $this->hari); @endphp
                @foreach ($tp->sortByDesc(fn ($r) => $ulang[$r->user_id] ?? 0)->take(6) as $r)
                    <a href="{{ route('pegawai.profil', $r->user_id) }}" wire:navigate class="flex items-center gap-2.5 rounded-lg py-1 hover:bg-surface">
                        <flux:avatar :name="$r->user->name" size="xs" />
                        <div class="flex min-w-0 flex-1 flex-col"><span class="truncate text-[13px] font-semibold">{{ $r->user->name }}</span>
                            <span class="truncate text-[11px] text-muted">{{ $r->user->jabatan->unit->singkatan }} · {{ \App\Models\KelompokPembinaan::KATEGORI[$r->kategori] ?? '' }}</span></div>
                        <span class="b-chip {{ ($ulang[$r->user_id] ?? 0) >= 3 ? 'bg-red-50 text-red-700' : 'bg-surface text-muted' }}">{{ $ulang[$r->user_id] ?? 1 }}× 7 hari</span>
                    </a>
                @endforeach
                @if ($tp->count() > 6)<span class="text-xs text-muted">+ {{ $tp->count() - 6 }} pegawai lainnya</span>@endif
                @if (\App\Support\Akses::boleh('pembinaan'))
                    <a href="{{ route('pembinaan') }}" wire:navigate class="b-btn-navy">Kelompokkan &amp; arahkan</a>
                @endif
            </section>

            <div class="flex flex-col gap-3 lg:gap-5">
                <button wire:click="buka('tuntas')" class="b-card flex flex-col gap-2 text-left">
                    <div class="flex justify-between"><h2 class="b-h2">Penyelesaian tugas per unit</h2><span class="text-xs text-muted">hari ini · lihat sumber</span></div>
                    @foreach ($this->bidang as $u)
                        @php $r = $rek->whereIn('jabatan_id', $u->jabIds); $v = $r->sum('tugas_total') ? round($r->sum('tugas_tuntas') * 100 / $r->sum('tugas_total')) : 0; @endphp
                        <div class="flex flex-col gap-1"><div class="flex justify-between text-xs"><span>{{ $u->singkatan ?? $u->nama }}</span><b>{{ $v }}%</b></div>
                            <x-brief.bar :pct="$v" :color="$v >= 80 ? 'bg-green-600' : ($v >= 60 ? 'bg-gold-500' : 'bg-red-700')" /></div>
                    @endforeach
                </button>
                @php
                    $nilai = $this->nilaiMinggu;
                    $rendah = collect($nilai)->sortBy(1)->take(2);
                @endphp
                <section class="b-card flex flex-col gap-3" data-test="nilai-brief">
                    <div class="flex justify-between"><h2 class="b-h2">Nilai BRIEF minggu ini</h2><span class="text-xs text-muted">skor 0–100</span></div>
                    <div class="grid grid-cols-5 gap-2">
                        @foreach ($nilai as $h => [$nama, $skor, $komp])
                            @php $ai = $this->analisaMinggu[$h] ?? null; @endphp
                            <button type="button" wire:click="bukaNilai('{{ $h }}')" aria-label="{{ $nama }} {{ $skor }}. Lihat asal skor, kesimpulan, dan upaya" title="{{ $komp }}"
                                @class(['relative flex flex-col items-center gap-0.5 rounded-xl border-2 bg-navy-900 py-2.5 text-white transition hover:bg-navy-700',
                                    'border-transparent' => $skor >= 80, 'border-gold-500' => $skor >= 70 && $skor < 80, 'border-red-700' => $skor < 70])>
                                @if ($ai?->punyaHasil())<flux:icon name="sparkles" class="absolute top-1 right-1 size-3 text-gold-500" aria-label="Sudah dianalisa AI" />@endif
                                <span class="text-lg font-extrabold text-gold-500">{{ $h }}</span><span class="text-base font-bold">{{ $skor }}</span><span class="text-[10px] text-navy-200">{{ $nama }}</span>
                            </button>
                        @endforeach
                    </div>
                    <button type="button" wire:click="bukaNilai('{{ $rendah->keys()->first() }}')" class="rounded-xl border border-line p-2.5 text-left text-xs leading-relaxed hover:border-navy-300">
                        <b>Kesimpulan:</b> {{ $rendah->map(fn ($v) => $v[0].' ('.$v[1].')')->implode(' dan ') }} paling rendah. Ketuk huruf mana pun untuk melihat asal skor, penyebab, dan upaya perbaikan.
                    </button>
                </section>
            </div>
        </div>
    @else
        @php
            $p = $this->periodeData;
            $komp = collect($p['now'])->map(fn ($v, $k) => ['k' => $k, 'nama' => $v['label'], 'now' => $v['pct'], 'prev' => $p['prev'][$k]['pct'], 'd' => $v['pct'] - $p['prev'][$k]['pct'], 'ok' => $v['status'] === 'ok', 'target' => $v['target']]);
            $naik = $komp->sortByDesc('d')->first();
            $turun = $komp->sortBy('d')->first();
            $label = ['siap' => 'Konfirmasi SIAP', 'lapor' => 'Pegawai melapor', 'tuntas' => 'Tugas tuntas tepat waktu', 'arahan' => 'Arahan berjenjang tepat waktu'];
        @endphp
        <section class="flex flex-col gap-1 rounded-2xl bg-navy-900 p-4 text-white lg:p-6">
            <span class="b-kicker text-gold-500">{{ $tab === 'mingguan' ? 'Rapat evaluasi Jumat' : 'Evaluasi bulanan & dialog kinerja' }}</span>
            <span class="text-lg font-bold">{{ $komp->where('ok', true)->count() }} dari 8 indikator tercapai {{ strtolower($p['la']) }}</span>
            <span class="text-xs text-navy-200">Dihitung dari {{ $p['pegawai'] }} pegawai, {{ number_format($p['tugas'], 0, ',', '.') }} tugas, {{ $p['hari'] }} hari kerja. Dibandingkan dengan {{ strtolower($p['lb']) }}.</span>
        </section>

        <div class="grid gap-3 lg:grid-cols-2 lg:gap-5">
            <section class="b-card flex flex-col gap-1">
                <h2 class="b-h2 mb-1">Perbandingan dengan {{ strtolower($p['lb']) }}</h2>
                <div class="grid grid-cols-[1fr_3.5rem_3.5rem_3.5rem] gap-2 border-b border-line pb-1.5 text-[11px] font-bold text-muted"><span>Indikator</span><span class="text-right">{{ $p['la'] }}</span><span class="text-right">{{ $p['lb'] }}</span><span class="text-right">Selisih</span></div>
                @foreach ($komp as $c)
                    <button wire:click="buka('{{ $c['k'] }}')" class="grid grid-cols-[1fr_3.5rem_3.5rem_3.5rem] items-center gap-2 border-b border-line py-2 text-left text-[13px] last:border-0">
                        <span>{{ $c['nama'] }}</span>
                        <b class="text-right {{ $c['ok'] ? 'text-green-800' : 'text-gold-800' }}">{{ $c['now'] }}%</b>
                        <span class="text-right text-muted">{{ $c['prev'] }}%</span>
                        <b class="text-right {{ $c['d'] >= 0 ? 'text-green-800' : 'text-red-700' }}">{{ $c['d'] > 0 ? '+' : '' }}{{ $c['d'] }}</b>
                    </button>
                @endforeach
                <span class="pt-1 text-[11px] text-muted">Warna nilai: hijau tercapai, cokelat di bawah target.</span>
            </section>

            <section class="b-card flex flex-col gap-3">
                <h2 class="b-h2">{{ $tab === 'mingguan' ? 'Tren per hari' : 'Tren per minggu' }}</h2>
                <div class="grid grid-cols-2 gap-3">
                    @foreach ($p['tren'] as $k => $bars)
                        <div class="flex flex-col gap-1.5 rounded-xl border border-line p-3">
                            <div class="flex justify-between text-[11px]"><b>{{ $label[$k] }}</b><span class="text-muted">target {{ $p['now'][$k]['target'] }}%</span></div>
                            <div class="flex h-24 items-end gap-1.5" role="img" aria-label="Tren {{ $label[$k] }}">
                                @foreach ($bars as $b)
                                    <div class="flex flex-1 flex-col items-center justify-end gap-0.5">
                                        <span class="text-[10px] font-bold">{{ $b['v'] ?? '—' }}</span>
                                        <div class="w-full rounded-t {{ $b['v'] === null ? 'bg-line' : ($b['v'] >= $p['now'][$k]['target'] ? 'bg-green-600' : 'bg-gold-500') }}" style="height: {{ max(3, ($b['v'] ?? 3) * 0.7) }}px"></div>
                                        <span class="text-[10px] text-muted">{{ $b['label'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        </div>

        <div class="grid gap-3 lg:grid-cols-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2.5">
                <h2 class="b-h2">Pembinaan berkelanjutan</h2>
                <span class="b-sub">Pegawai tidak patuh ≥ {{ \App\Models\Pengaturan::int('aturan.ulang_teguran') }}× {{ strtolower($p['la']) }}</span>
                @php $fmax = max(1, $p['funnel'][0][1]); @endphp
                @foreach ($p['funnel'] as [$n, $v])
                    <div class="flex flex-col gap-1"><div class="flex justify-between text-xs"><span>{{ $n }}</span><b>{{ $v }} {{ $loop->first ? '' : '('.round($v * 100 / $fmax).'%)' }}</b></div>
                        <x-brief.bar :pct="$v * 100 / $fmax" :color="$loop->index === 1 ? 'bg-green-600' : ($loop->index === 0 ? 'bg-navy-700' : 'bg-gold-500')" h="h-3" /></div>
                @endforeach
                <a href="{{ route('pegawai', ['f' => 'ulang']) }}" wire:navigate class="text-xs font-bold text-green-600">Lihat pegawai yang berulang →</a>
            </section>

            <section class="b-card flex flex-col gap-2 lg:col-span-2">
                <h2 class="b-h2">Analisis dan justifikasi capaian</h2>
                @php
                    $hariNaik = collect($p['tren'][$naik['k']] ?? [])->filter(fn ($b) => $b['v'] !== null && $b['v'] >= $p['prev'][$naik['k']]['pct'])->count();
                    $nBars = collect($p['tren'][$naik['k']] ?? [])->whereNotNull('v')->count();
                    $analisis = [
                        ['Capaian', ($naik['d'] > 0 ? $naik['nama'].' naik '.$naik['d'].' poin menjadi '.$naik['now'].'%' : 'Tidak ada indikator yang naik signifikan').'. '.($nBars ? "Kenaikan terlihat pada $hariNaik dari $nBars ".($tab === 'mingguan' ? 'hari' : 'minggu').($hariNaik >= $nBars - 1 ? ', jadi merata, bukan lonjakan satu hari.' : ', belum merata; perlu dipantau.') : '')],
                        ['Penyebab', $turun['d'] < 0 ? $turun['nama'].' turun '.abs($turun['d']).' poin ('.$turun['now'].'% dari target '.$turun['target'].'%). Lihat rincian per unit dengan mengetuk indikatornya.' : 'Tidak ada indikator yang turun dibanding '.strtolower($p['lb']).'.'],
                        ['Justifikasi', 'Dasar data: '.$p['pegawai'].' pegawai, '.number_format($p['tugas'], 0, ',', '.').' tugas, '.$p['hari'].' hari kerja tercatat. Data sebelum penerapan BRIEF (catatan manual) tidak dibandingkan.'],
                    ];
                @endphp
                @foreach ($analisis as [$k, $t])
                    <div class="flex gap-3 border-b border-line pb-2 last:border-0"><span class="b-chip h-fit bg-navy-100 text-navy-900">{{ $k }}</span><span class="text-[13px] leading-relaxed">{{ $t }}</span></div>
                @endforeach
                <h2 class="b-h2 mt-2">{{ $tab === 'mingguan' ? 'Agenda minggu depan' : 'Agenda bulan depan' }}</h2>
                @php
                    $rec = $komp->where('ok', false)->sortBy(fn ($c) => $c['now'] - $c['target'])->take(3)->values();
                @endphp
                @forelse ($rec as $i => $c)
                    <div class="flex gap-2 text-[13px]"><span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-gold-500 text-[11px] font-bold text-navy-900">{{ $i + 1 }}</span>Naikkan {{ strtolower($c['nama']) }} dari {{ $c['now'] }}% ke target {{ $c['target'] }}%.</div>
                @empty
                    <span class="text-[13px] text-green-800">Seluruh indikator tercapai. Pertahankan dan beri apresiasi tim.</span>
                @endforelse
                @if ($tab === 'bulanan')
                    <button wire:click="ekspor" class="b-btn-outline mt-2 w-fit"><flux:icon name="arrow-down-tray" class="size-4" /> Ekspor rekap untuk SKP (CSV)</button>
                @endif
            </section>
        </div>
    @endif
    </x-brief.page>
@endif

    <x-brief.sheet show="sheet" :judul="$detail ? \App\Services\EvaluasiService::INDIKATOR[$detail][0] : ''">
        @if ($detail && ! $huruf)
            @php $d = $tab === 'harian' ? $ind[$detail] : $this->periodeData['now'][$detail]; @endphp
            <div class="flex items-center gap-4">
                <x-brief.donut :pct="$d['pct']" :status="$d['status']" size="88" />
                <div class="flex flex-col gap-1 text-[13px]">
                    <span><b>Rumus:</b> {{ $d['rumus'] }}</span>
                    <span><b>Sumber:</b> {{ $d['sumber'] }}</span>
                    <span><b>Nilai:</b> {{ $d['a'] }} / {{ $d['b'] }} {{ $d['satuan'] }} · <b>Target</b> {{ $d['target'] }}%</span>
                </div>
            </div>
            <h3 class="mt-4 mb-2 text-sm font-bold">Rincian per unit</h3>
            @foreach ($this->rincian as [$u, $v])
                <div class="grid grid-cols-[1fr_5rem_3rem] items-center gap-2 py-1 text-xs">
                    <span>{{ $u }}</span><x-brief.bar :pct="$v['pct']" :color="$v['status'] === 'ok' ? 'bg-green-600' : ($v['status'] === 'dekat' ? 'bg-gold-500' : 'bg-red-700')" /><b class="text-right">{{ $v['pct'] }}%</b>
                </div>
            @endforeach
            <button type="button" @click="open = false" class="b-btn-outline mt-4 w-full">Tutup</button>
        @endif
    </x-brief.sheet>
</div>
