<?php

use App\Models\RekapHarian;
use App\Models\User;
use App\Services\EvaluasiService;
use App\Support\Akses;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Semua Pegawai')] class extends Component {
    #[Url]
    public string $f = 'semua';
    #[Url]
    public string $cari = '';

    public function mount(): void
    {
        app(EvaluasiService::class)->segarkanHariIni();
    }

    #[Computed]
    public function data()
    {
        $lingkup = Akses::lingkupJabatanIds();
        $users = User::where('aktif', true)->whereNotNull('jabatan_id')
            ->whereHas('jabatan', fn ($q) => $q->where('jenjang', '!=', 'kadis'))
            ->when($lingkup !== null, fn ($q) => $q->whereIn('jabatan_id', $lingkup))
            ->with('jabatan.unit')->orderBy('name')->get();
        $dari = now()->subDays(30)->toDateString();
        $agg = RekapHarian::whereIn('user_id', $users->pluck('id'))->where('tanggal', '>=', $dari)
            ->select('user_id', DB::raw('avg(skor) as skor'), DB::raw('sum(case when patuh then 0 else 1 end) as tp'), DB::raw('avg(tugas_total) as beban'))
            ->groupBy('user_id')->get()->keyBy('user_id');
        $w1 = RekapHarian::whereIn('user_id', $users->pluck('id'))->whereBetween('tanggal', [now()->startOfWeek()->subWeeks(3)->toDateString(), now()->startOfWeek()->subWeeks(3)->endOfWeek()->toDateString()])
            ->select('user_id', DB::raw('avg(skor) as s'))->groupBy('user_id')->pluck('s', 'user_id');
        $w4 = RekapHarian::whereIn('user_id', $users->pluck('id'))->where('tanggal', '>=', now()->startOfWeek()->subWeek()->toDateString())
            ->select('user_id', DB::raw('avg(skor) as s'))->groupBy('user_id')->pluck('s', 'user_id');
        $hari = RekapHarian::whereIn('user_id', $users->pluck('id'))->where('tanggal', today()->toDateString())->get()->keyBy('user_id');
        $tp14 = RekapHarian::whereIn('user_id', $users->pluck('id'))->where('tanggal', '>=', now()->subDays(14)->toDateString())->where('patuh', false)
            ->select('user_id', DB::raw('count(*) as n'))->groupBy('user_id')->pluck('n', 'user_id');

        return $users->map(function ($u) use ($agg, $w1, $w4, $hari, $tp14) {
            $a = $agg[$u->id] ?? null;
            $h = $hari[$u->id] ?? null;
            $skor = (int) round($a->skor ?? 0);
            $trend = isset($w1[$u->id], $w4[$u->id]) ? (int) round($w4[$u->id] - $w1[$u->id]) : 0;
            $bebas = \App\Models\BebasTugas::untuk($u);
            $today = $bebas ? 'Bebas tugas · '.$bebas->jenisLabel().' s.d. '.$bebas->sampai->translatedFormat('j M') : (! $h ? 'Belum ada data hari ini' : (! $h->siap ? ($h->siap_wajib ? 'Belum SIAP' : 'Menunggu tugas atasan') : 'SIAP'.($h->lokasi === 'luar' ? ' · luar area tanpa izin' : ($h->lokasi === 'dinas' ? ' · dinas luar' : '')))).($h && $h->siap ? ' · '.($h->laporan ? $h->laporan.' laporan' : 'belum melapor') : '');
            $st = ($h && ! $h->patuh) || $skor < 65 ? 'red' : ($skor < 80 ? 'gold' : 'green');

            return (object) ['u' => $u, 'skor' => $skor, 'trend' => $trend, 'today' => $today, 'st' => $st,
                'ulang' => ($tp14[$u->id] ?? 0) >= 3, 'beban' => ($a->beban ?? 0) >= 5, 'tp14' => $tp14[$u->id] ?? 0];
        });
    }

    #[Computed]
    public function hitung(): array
    {
        $d = $this->data;

        return ['semua' => $d->count(), 'perhatian' => $d->where('st', '!=', 'green')->count(), 'ulang' => $d->where('ulang', true)->count(), 'beban' => $d->where('beban', true)->count()];
    }
}; ?>

@php
    $rows = $this->data->filter(fn ($r) => match ($f) {
        'perhatian' => $r->st !== 'green', 'ulang' => $r->ulang, 'beban' => $r->beban, default => true,
    })->filter(fn ($r) => $cari === '' || str_contains(mb_strtolower($r->u->name.' '.$r->u->jabatan->nama.' '.$r->u->jabatan->unit->nama.' '.$r->u->nip), mb_strtolower($cari)))
      ->sortBy(fn ($r) => [$r->st === 'red' ? 0 : ($r->st === 'gold' ? 1 : 2), $r->skor]);
    $h = $this->hitung;
    $dot = ['red' => 'bg-red-700', 'gold' => 'bg-gold-500', 'green' => 'bg-green-600'];
@endphp
<div>
    <x-brief.hero :kicker="(\App\Support\Akses::lingkupJabatanIds() === null ? 'Seluruh jenjang' : 'Lingkup '.\App\Support\Akses::jabatan()->nama).' · '.now()->translatedFormat('j M Y · H.i')" :title="'Semua Pegawai · '.$h['semua']" />

    <x-brief.page>
        <div class="flex flex-col gap-2.5 lg:flex-row lg:items-center">
            <div class="relative lg:w-96">
                <flux:icon name="magnifying-glass" class="absolute top-3 left-3 size-4 text-muted" />
                <input wire:model.live.debounce.300ms="cari" class="b-input ps-9" placeholder="Cari nama, NIP, jabatan, atau unit" aria-label="Cari pegawai">
            </div>
            <div class="flex gap-1.5 overflow-x-auto pb-1">
                @foreach (['semua' => 'Semua · '.$h['semua'], 'perhatian' => 'Perlu perhatian · '.$h['perhatian'], 'ulang' => 'Berulang · '.$h['ulang'], 'beban' => 'Beban berlebih · '.$h['beban']] as $k => $v)
                    <button wire:click="$set('f', '{{ $k }}')" @class(['b-pill shrink-0', 'b-pill-on' => $f === $k, 'b-pill-off' => $f !== $k])>{{ $v }}</button>
                @endforeach
            </div>
        </div>

        {{-- HP: kartu; desktop: tabel --}}
        <div class="flex flex-col gap-2 lg:hidden">
            @forelse ($rows as $r)
                <a href="{{ route('pegawai.profil', $r->u) }}" wire:navigate class="flex items-center gap-3 rounded-2xl border border-line bg-white p-3">
                    <span class="size-2.5 shrink-0 rounded-full {{ $dot[$r->st] }}"></span>
                    <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="truncate text-sm font-bold">{{ $r->u->name }}</span>
                        <span class="truncate text-xs text-muted">{{ $r->u->jabatan->nama }} · {{ $r->u->jabatan->unit->singkatan }}</span>
                        <span class="truncate text-xs">{{ $r->today }}</span>
                    </div>
                    <div class="flex flex-col items-end">
                        <span class="text-lg font-extrabold">{{ $r->skor }}</span>
                        <span class="text-[11px] font-semibold {{ $r->trend > 0 ? 'text-green-800' : ($r->trend < 0 ? 'text-red-700' : 'text-muted') }}">{{ $r->trend > 0 ? '▲ '.$r->trend : ($r->trend < 0 ? '▼ '.abs($r->trend) : 'stabil') }}</span>
                    </div>
                </a>
            @empty
                <x-brief.kosong judul="Tidak ada pegawai yang cocok">Ubah filter atau kata kunci.</x-brief.kosong>
            @endforelse
        </div>
        <section class="hidden overflow-hidden rounded-2xl border border-line bg-white lg:block">
            <table class="b-table">
                <thead><tr><th class="w-8"></th><th>Pegawai</th><th>Jabatan · unit</th><th>Hari ini</th><th class="text-right">Skor 30 hari</th><th class="text-right">Tren 4 mgg</th><th class="text-right">Tidak patuh 14 hr</th></tr></thead>
                <tbody>
                    @forelse ($rows as $r)
                        <tr class="cursor-pointer hover:bg-surface" onclick="Livewire.navigate('{{ route('pegawai.profil', $r->u) }}')">
                            <td><span class="inline-block size-2.5 rounded-full {{ $dot[$r->st] }}"></span></td>
                            <td><div class="font-bold">{{ $r->u->name }}</div><div class="text-xs text-muted">{{ $r->u->nip ?? $r->u->status_kepegawaian }}</div></td>
                            <td><div>{{ $r->u->jabatan->nama }}</div><div class="text-xs text-muted">{{ $r->u->jabatan->unit->nama }}</div></td>
                            <td class="text-xs">{{ $r->today }}</td>
                            <td class="text-right text-base font-extrabold">{{ $r->skor }}</td>
                            <td class="text-right text-xs font-semibold {{ $r->trend > 0 ? 'text-green-800' : ($r->trend < 0 ? 'text-red-700' : 'text-muted') }}">{{ $r->trend > 0 ? '▲ '.$r->trend.' poin' : ($r->trend < 0 ? '▼ '.abs($r->trend).' poin' : 'stabil') }}</td>
                            <td class="text-right">{{ $r->tp14 ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-8 text-center text-muted">Tidak ada pegawai yang cocok.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
        <span class="text-[11px] text-muted">Skor = rata-rata kepatuhan dan hasil 30 hari terakhir (SIAP 30, melapor 30, tugas tuntas 25, bukti 15). Tidak ada papan peringkat terbuka — hanya untuk pembinaan.</span>
    </x-brief.page>
</div>
