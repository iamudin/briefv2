<?php

use App\Models\Tugas;
use App\Support\Akses;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Dashboard staf: statistik tugas (semua, tuntas, sebagian, ada kendala) berdasarkan
 * hasil laporan terakhir, dan riwayat tugas dikelompokkan per minggu (Senin–Minggu).
 * Data staf melekat pada user (Tugas::milik).
 */
new #[Title('Dashboard Saya')] class extends Component {
    #[Url]
    public string $periode = 'bulan';

    public const PERIODE = ['minggu' => 'Minggu ini', 'bulan' => 'Bulan ini', '3bulan' => '3 bulan'];

    /** Kategori hasil: kunci => [label, nada chip, warna batang]. */
    public const KATEGORI = [
        'tuntas' => ['Tuntas', 'green', 'bg-green-600'],
        'sebagian' => ['Sebagian', 'gold', 'bg-gold-500'],
        'kendala' => ['Ada kendala', 'red', 'bg-red-700'],
        'belum' => ['Belum dilaporkan', 'gray', 'bg-navy-300'],
    ];

    public function mulai(): CarbonInterface
    {
        return match ($this->periode) {
            'minggu' => today()->startOfWeek(CarbonInterface::MONDAY),
            '3bulan' => today()->subWeeks(12)->startOfWeek(CarbonInterface::MONDAY),
            default => today()->startOfMonth(),
        };
    }

    #[Computed]
    public function tugas(): Collection
    {
        if (! array_key_exists($this->periode, self::PERIODE)) {
            $this->periode = 'bulan';
        }

        return Tugas::milik(auth()->user(), Akses::jabatan())->aktif()
            ->whereBetween('tanggal', [$this->mulai()->toDateString(), today()->toDateString()])
            ->with(['laporanTerakhir.buktis', 'pemberiJabatan'])
            ->orderByDesc('tanggal')->orderByDesc('id')
            ->get();
    }

    /** Kategori hasil sebuah tugas (dari laporan terakhir). */
    public static function kategori(Tugas $t): string
    {
        return $t->laporanTerakhir?->status_hasil ?? 'belum';
    }

    /** @return array<string, int> */
    public static function hitung(Collection $tugas): array
    {
        $per = $tugas->countBy(fn (Tugas $t) => self::kategori($t));

        return ['semua' => $tugas->count()] + collect(self::KATEGORI)->map(fn ($v, $k) => (int) ($per[$k] ?? 0))->all();
    }

    #[Computed]
    public function mingguan(): Collection
    {
        return $this->tugas->groupBy(fn (Tugas $t) => $t->tanggal->startOfWeek(CarbonInterface::MONDAY)->toDateString());
    }
}; ?>

@php
    $stat = $this->hitung($this->tugas);
    $pct = fn ($n) => $stat['semua'] ? (int) round($n / $stat['semua'] * 100) : 0;
    $kartu = [
        ['semua', 'Semua tugas', 'clipboard-document-list', 'text-navy-900', 'bg-navy-50'],
        ['tuntas', 'Tuntas', 'check-circle', 'text-green-800', 'bg-green-100'],
        ['sebagian', 'Sebagian', 'adjustments-horizontal', 'text-gold-800', 'bg-gold-50'],
        ['kendala', 'Ada kendala', 'exclamation-triangle', 'text-red-700', 'bg-red-50'],
    ];
    $kat = \App\Models\Laporan::HASIL;
    $verifikasiTone = ['tuntas' => 'green', 'dilaporkan' => 'navy', 'dikembalikan' => 'red', 'baru' => 'gray'];
    $toneKelas = ['green' => 'bg-green-100 text-green-800', 'gold' => 'bg-gold-50 text-gold-800', 'red' => 'bg-red-50 text-red-700', 'gray' => 'bg-surface text-muted'];
@endphp
<div>
    <x-brief.hero :kicker="'Statistik tugas · '.$this->mulai()->translatedFormat('j M').' – '.today()->translatedFormat('j M Y')" title="Dashboard Saya">
        <x-brief.tabs :tabs="$this::PERIODE" :active="$periode" model="periode" />
    </x-brief.hero>

    <x-brief.page class="lg:max-w-5xl">
        {{-- Statistik --}}
        <section class="grid grid-cols-2 gap-2.5 lg:grid-cols-4 lg:gap-4" aria-label="Statistik tugas">
            @foreach ($kartu as [$k, $label, $icon, $warna, $latar])
                <div class="b-card flex flex-col gap-2 !p-3.5 lg:!p-4" data-stat="{{ $k }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-bold text-muted">{{ $label }}</span>
                        <span class="flex size-8 items-center justify-center rounded-lg {{ $latar }}"><flux:icon :name="$icon" class="size-5 {{ $warna }}" /></span>
                    </div>
                    <div class="flex items-baseline gap-1.5">
                        <span class="text-[28px] font-extrabold leading-none {{ $warna }}">{{ $stat[$k] }}</span>
                        @if ($k !== 'semua')<span class="text-xs font-bold text-muted">{{ $pct($stat[$k]) }}%</span>@endif
                    </div>
                    @if ($k === 'semua')
                        <span class="text-[11px] text-muted">{{ $stat['belum'] }} belum dilaporkan</span>
                    @else
                        <x-brief.bar :pct="$pct($stat[$k])" :color="$this::KATEGORI[$k][2]" />
                    @endif
                </div>
            @endforeach
        </section>

        @if ($stat['semua'])
            <section class="b-card flex flex-col gap-2">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="b-h2">Komposisi hasil</h2>
                    <span class="text-xs text-muted">{{ $stat['semua'] }} tugas</span>
                </div>
                <div class="flex h-3 overflow-hidden rounded-full bg-line" role="img" aria-label="Tuntas {{ $pct($stat['tuntas']) }}%, sebagian {{ $pct($stat['sebagian']) }}%, ada kendala {{ $pct($stat['kendala']) }}%, belum dilaporkan {{ $pct($stat['belum']) }}%">
                    @foreach ($this::KATEGORI as $k => [$l, $tone, $bar])
                        @if ($stat[$k])<div class="{{ $bar }} h-3" style="width: {{ $stat[$k] / $stat['semua'] * 100 }}%"></div>@endif
                    @endforeach
                </div>
                <div class="flex flex-wrap gap-x-4 gap-y-1 text-[11px] text-muted">
                    @foreach ($this::KATEGORI as $k => [$l, $tone, $bar])
                        <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-full {{ $bar }}"></span>{{ $l }} · <b class="text-ink">{{ $stat[$k] }}</b></span>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Riwayat per minggu --}}
        <div class="flex items-center justify-between gap-2 pt-1">
            <h2 class="b-h2">Riwayat tugas per minggu</h2>
            <span class="text-xs text-muted">Klik badge untuk memfilter · status = hasil laporan terakhir</span>
        </div>

        @forelse ($this->mingguan as $senin => $daftar)
            @php
                $awal = \Illuminate\Support\Facades\Date::parse($senin);
                $akhir = $awal->addDays(6);
                $s = $this->hitung($daftar);
                $mingguIni = $awal->isSameDay(today()->startOfWeek(\Carbon\CarbonInterface::MONDAY));
            @endphp
            {{-- f = filter kategori minggu ini (klik badge); null = semua --}}
            <details wire:key="w-{{ $senin }}" x-data="{ f: null }" class="b-card group !p-0" @if ($loop->first) open @endif>
                <summary class="flex cursor-pointer list-none flex-col gap-2 p-3.5 lg:p-4 [&::-webkit-details-marker]:hidden">
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex min-w-0 flex-col">
                            <span class="text-sm font-bold">Minggu ke-{{ $awal->isoWeek() }}{{ $mingguIni ? ' · minggu ini' : '' }}</span>
                            <span class="text-xs text-muted">{{ $awal->translatedFormat('j M') }} – {{ $akhir->translatedFormat('j M Y') }}</span>
                        </div>
                        <div class="flex shrink-0 items-center gap-2">
                            <span class="text-xs font-bold text-muted">{{ $s['semua'] }} tugas</span>
                            <flux:icon name="chevron-down" class="size-4 text-muted transition group-open:rotate-180" />
                        </div>
                    </div>
                    <div class="flex flex-wrap items-center gap-1" role="group" aria-label="Filter status tugas minggu ini">
                        @foreach ($this::KATEGORI as $k => [$l, $tone])
                            @if ($s[$k])
                                <button type="button" data-filter="{{ $k }}" title="Tampilkan hanya: {{ $l }}"
                                    @click.prevent.stop="f = f === '{{ $k }}' ? null : '{{ $k }}'; $el.closest('details').open = true"
                                    :aria-pressed="f === '{{ $k }}'"
                                    :class="f === '{{ $k }}' ? 'ring-2 ring-current ring-offset-1' : (f ? 'opacity-45' : '')"
                                    class="b-chip cursor-pointer transition hover:brightness-95 {{ $toneKelas[$tone] }}">{{ $l }} {{ $s[$k] }}</button>
                            @endif
                        @endforeach
                        <button type="button" x-show="f" x-cloak @click.prevent.stop="f = null" class="ms-1 text-[11px] font-bold text-navy-700 underline">Tampilkan semua</button>
                    </div>
                </summary>
                <ul class="flex flex-col border-t border-line">
                    @foreach ($daftar as $t)
                        @php $k = $this->kategori($t); @endphp
                        <li wire:key="t-{{ $t->id }}" x-show="! f || f === '{{ $k }}'" class="flex items-start gap-3 border-b border-line px-3.5 py-2.5 last:border-0 lg:px-4">
                            <div class="flex w-11 shrink-0 flex-col items-center rounded-lg bg-surface py-1 text-center">
                                <span class="text-[10px] font-bold uppercase text-muted">{{ $t->tanggal->translatedFormat('D') }}</span>
                                <span class="text-sm font-extrabold leading-tight">{{ $t->tanggal->format('d') }}</span>
                            </div>
                            <div class="flex min-w-0 flex-1 flex-col gap-1">
                                <span class="text-sm font-semibold">{{ $t->judul }}</span>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <x-brief.tag :sumber="$t->sumber" />
                                    @if ($t->laporanTerakhir)<span class="text-[11px] text-muted">dilaporkan {{ $t->laporanTerakhir->dilaporkan_at?->format('d/m H.i') }}</span>@else<span class="text-[11px] text-muted">tenggat {{ $t->tenggat }}</span>@endif
                                </div>
                                @if ($t->laporanTerakhir?->hasil)<p class="text-xs text-muted">{{ str($t->laporanTerakhir->hasil)->limit(120) }}</p>@endif
                                {{-- Lampiran: berkas dari atasan pada tugas, dan bukti pada laporan terakhir --}}
                                @if ($t->punyaLampiran())
                                    <a href="{{ route('tugas.lampiran', $t) }}" target="_blank" data-lampiran-tugas="{{ $t->id }}"
                                       class="flex w-fit max-w-full items-center gap-1.5 rounded-lg border border-navy-100 bg-navy-50 px-2.5 py-1 text-xs font-semibold text-navy-900 hover:border-navy-300">
                                        <flux:icon name="paper-clip" variant="micro" class="size-3.5 shrink-0" />
                                        <span class="truncate">Lampiran dari {{ $t->pemberiJabatan?->nama ?? 'atasan' }}: {{ $t->lampiran_nama }}</span>
                                    </a>
                                @endif
                                @if ($t->laporanTerakhir?->buktis->isNotEmpty())
                                    <div class="flex flex-col gap-1">
                                        <span class="text-[11px] font-semibold text-muted">Bukti laporan ({{ $t->laporanTerakhir->buktis->count() }})</span>
                                        <x-brief.bukti :buktis="$t->laporanTerakhir->buktis" ukuran="size-12" />
                                    </div>
                                @endif
                            </div>
                            <div class="flex shrink-0 flex-col items-end gap-1">
                                <x-brief.status :tone="$this::KATEGORI[$k][1] ?? 'gray'">{{ $kat[$k] ?? 'Belum dilaporkan' }}</x-brief.status>
                                @if ($t->status !== 'baru')<x-brief.status :tone="$verifikasiTone[$t->status] ?? 'gray'" class="!text-[10px]">{{ \App\Models\Tugas::STATUS[$t->status] ?? $t->status }}</x-brief.status>@endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </details>
        @empty
            <x-brief.kosong icon="clipboard-document-list" judul="Belum ada tugas pada periode ini">Tugas dari atasan, tupoksi, dan inisiatif yang Anda kerjakan akan tampil di sini.</x-brief.kosong>
        @endforelse
    </x-brief.page>
</div>
