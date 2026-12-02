<?php

use App\Models\Arahan;
use App\Models\Tugas;
use App\Models\User;
use App\Services\ArahanService;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Jam;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Bagi Tugas')] class extends Component {
    public string $arahanTim = '';
    public array $baris = [];
    public array $alihKe = [];

    public function mount(): void
    {
        $this->arahanTim = $this->arahan?->isi ?? '';
        $this->baris = [['judul' => '', 'pic' => '', 'tenggat' => '13.00', 'output' => '']];
    }

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function anggota()
    {
        return $this->jabatan->stafLangsung();
    }

    #[Computed]
    public function arahan(): ?Arahan
    {
        return Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $this->jabatan->id)->first();
    }

    #[Computed]
    public function arahanAtasan(): ?Arahan
    {
        return $this->jabatan->atasan_id ? Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $this->jabatan->atasan_id)->with('pengirimJabatan')->first() : null;
    }

    /** Tugas yang masuk ke jabatan saya (dari atasan/rutin) dan bisa diturunkan ke anggota. */
    #[Computed]
    public function masuk()
    {
        return Tugas::where('tanggal', today()->toDateString())->where('pic_jabatan_id', $this->jabatan->id)->whereNull('pic_user_id')
            ->where('status', 'baru')->aktif()->with('pemberiJabatan')->orderBy('tenggat')->get();
    }

    #[Computed]
    public function beban()
    {
        return Tugas::where('tanggal', today()->toDateString())->whereIn('pic_user_id', $this->anggota->pluck('id'))->aktif()
            ->get()->groupBy('pic_user_id');
    }

    #[Computed]
    public function khususHariIni()
    {
        return Tugas::where('tanggal', today()->toDateString())->where('pemberi_jabatan_id', $this->jabatan->id)->whereNotNull('pic_user_id')
            ->whereIn('sumber', ['atasan', 'prioritas'])->aktif()->with('picUser')->latest()->get();
    }

    public function tambahBaris(): void
    {
        $this->baris[] = ['judul' => '', 'pic' => '', 'tenggat' => '13.00', 'output' => ''];
    }

    public function hapusBaris(int $i): void
    {
        unset($this->baris[$i]);
        $this->baris = array_values($this->baris) ?: [['judul' => '', 'pic' => '', 'tenggat' => '13.00', 'output' => '']];
    }

    public function alihkan(int $tugasId): void
    {
        $t = $this->masuk->firstWhere('id', $tugasId);
        $ke = $this->anggota->firstWhere('id', (int) ($this->alihKe[$tugasId] ?? 0));
        if (! $t || ! $ke) {
            Flux::toast(variant: 'warning', text: 'Pilih anggota tujuan terlebih dahulu.');

            return;
        }
        app(TugasService::class)->alihkan($t, $ke, $this->jabatan, auth()->user());
        unset($this->masuk, $this->beban, $this->khususHariIni);
        Flux::toast(variant: 'success', text: 'Tugas diturunkan ke '.$ke->name.'.');
    }

    /** Ratakan: pindahkan tugas atasan yang belum dikerjakan dari anggota terberat ke anggota yang kosong. */
    public function ratakan(): void
    {
        $svc = app(TugasService::class);
        $n = 0;
        for ($loop = 0; $loop < 10; $loop++) {
            $beban = $this->anggota->mapWithKeys(fn ($u) => [$u->id => Tugas::where('tanggal', today()->toDateString())->where('pic_user_id', $u->id)->aktif()->count()]);
            $kosong = $beban->filter(fn ($c) => $c === 0)->keys()->first();
            $berat = $beban->sortDesc()->keys()->first();
            if (! $kosong || $beban[$berat] < 3) {
                break;
            }
            $t = Tugas::where('tanggal', today()->toDateString())->where('pic_user_id', $berat)->whereIn('sumber', ['atasan', 'prioritas'])
                ->where('status', 'baru')->latest()->first();
            if (! $t) {
                break;
            }
            $svc->alihkan($t, $this->anggota->firstWhere('id', $kosong), $this->jabatan, auth()->user());
            $n++;
        }
        unset($this->beban, $this->khususHariIni);
        Flux::toast(variant: $n ? 'success' : 'warning', text: $n ? "$n tugas dialihkan ke anggota yang kosong." : 'Tidak ada tugas atasan yang bisa dialihkan. Tambahkan tugas khusus untuk anggota yang kosong.');
    }

    public function bagikan(): void
    {
        $this->validate([
            'arahanTim' => 'required|min:5|max:1000',
            'baris.*.judul' => 'nullable|max:250',
            'baris.*.pic' => 'required_with:baris.*.judul',
            'baris.*.tenggat' => ['nullable', 'regex:/^\d{2}[.:]\d{2}$/'],
        ], ['baris.*.pic.required_with' => 'Pilih PIC untuk tugas ini.'], ['arahanTim' => 'arahan untuk tim']);

        $arahan = app(ArahanService::class)->kirim($this->jabatan, auth()->user(), $this->arahanTim, $this->arahanAtasan);
        $svc = app(TugasService::class);
        $n = 0;
        foreach ($this->baris as $b) {
            if (blank($b['judul'])) {
                continue;
            }
            $staf = $this->anggota->firstWhere('id', (int) $b['pic']);
            if ($staf) {
                $svc->beriTugas(['judul' => $b['judul'], 'tenggat' => str_replace(':', '.', $b['tenggat'] ?: '14.30'), 'output' => $b['output'] ?: null, 'arahan_id' => $arahan->id], $this->jabatan, auth()->user(), $staf);
                $n++;
            }
        }
        foreach ($this->anggota as $u) {
            \App\Models\Notifikasi::kirim(null, $u, 'Arahan tim dari '.$this->jabatan->nama, str($this->arahanTim)->limit(140), route('hari-ini'), 'arahan');
        }
        $this->baris = [['judul' => '', 'pic' => '', 'tenggat' => '13.00', 'output' => '']];
        unset($this->arahan, $this->beban, $this->khususHariIni);
        Flux::toast(variant: 'success', text: 'Dibagikan ke '.$this->anggota->count().' anggota'.($n ? " · $n tugas khusus" : '').($arahan->terlambat ? ' (terlambat)' : ' · tepat waktu').'.');
    }
}; ?>

@php
    $a = $this->arahan;
    $batas = \App\Support\Jam::batas('batas_eselon4');
    $beban = $this->beban;
    $maks = max(6, $this->anggota->map(fn ($u) => ($beban[$u->id] ?? collect())->count())->max() ?? 0);
    $kosong = $this->anggota->filter(fn ($u) => ($beban[$u->id] ?? collect())->isEmpty())->count();
@endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Bagi Tugas ke Anggota"
        :badge="$a ? ($a->terlambat ? 'Terkirim '.$a->dikirim_at->format('H.i').' · terlambat' : 'Tepat waktu ✓') : 'Batas '.\App\Support\Jam::teks('batas_eselon4').' · '.\App\Support\Jam::sisa($batas)"
        :tone="$a ? ($a->terlambat ? 'red' : 'green') : (now()->gt($batas) ? 'red' : 'gold')">
        <div class="grid grid-cols-2 gap-1 rounded-xl bg-navy-700 p-1">
            <span class="rounded-lg bg-white px-2 py-2 text-center text-xs font-bold text-navy-900 lg:text-sm">Pagi · bagi tugas</span>
            <a href="{{ route('tim.verifikasi') }}" wire:navigate class="rounded-lg px-2 py-2 text-center text-xs font-bold text-navy-200 hover:text-white lg:text-sm">Sore · verifikasi</a>
        </div>
    </x-brief.hero>

    <x-brief.page class="lg:grid lg:grid-cols-2 lg:items-start">
        <div class="flex flex-col gap-3 lg:gap-5">
            @if ($this->arahanAtasan)
                <section class="flex flex-col gap-1 rounded-2xl bg-navy-900 p-4 text-white">
                    <span class="b-kicker text-gold-500">Dari {{ $this->arahanAtasan->pengirimJabatan->nama }} · {{ $this->arahanAtasan->dikirim_at->format('H.i') }}</span>
                    <span class="text-sm font-medium leading-relaxed">{{ $this->arahanAtasan->isi }}</span>
                </section>
            @else
                <section class="rounded-2xl border border-gold-200 bg-gold-50 p-3.5 text-xs text-gold-800">Arahan dari {{ $this->jabatan->atasan?->nama ?? 'atasan' }} belum diterima hari ini. Tugas rutin tetap berjalan.</section>
            @endif

            @if ($this->masuk->isNotEmpty())
                <section class="b-card flex flex-col gap-2.5">
                    <div><h2 class="b-h2">Tugas masuk untuk tim</h2><span class="b-sub">Dari atasan dan setup jabatan. Turunkan ke anggota yang tepat.</span></div>
                    @foreach ($this->masuk as $t)
                        <div class="flex flex-col gap-2 rounded-xl border border-line p-3" wire:key="m-{{ $t->id }}">
                            <div class="flex flex-wrap items-center gap-1.5"><span class="text-sm font-semibold">{{ $t->judul }}</span><x-brief.tag :sumber="$t->sumber" /></div>
                            <span class="text-xs text-muted">Dari {{ $t->pemberiJabatan?->nama ?? '—' }} · tenggat {{ $t->tenggat }}</span>
                            <div class="flex gap-2">
                                <select wire:model="alihKe.{{ $t->id }}" class="b-input" aria-label="Anggota tujuan">
                                    <option value="">Pilih anggota…</option>
                                    @foreach ($this->anggota as $u)<option value="{{ $u->id }}">{{ $u->name }} ({{ ($beban[$u->id] ?? collect())->count() }} tugas)</option>@endforeach
                                </select>
                                <button type="button" wire:click="alihkan({{ $t->id }})" class="b-btn-navy shrink-0">Turunkan</button>
                            </div>
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-baseline justify-between">
                    <h2 class="b-h2">Beban anggota hari ini</h2>
                    <span @class(['text-xs font-bold', 'text-red-700' => $kosong, 'text-green-800' => ! $kosong])>{{ $kosong ? $kosong.' anggota tanpa tugas' : 'Semua anggota punya tugas' }}</span>
                </div>
                @forelse ($this->anggota as $u)
                    @php $n = ($beban[$u->id] ?? collect())->count(); @endphp
                    <a href="{{ route('pegawai.profil', $u) }}" wire:navigate class="grid grid-cols-[minmax(0,9rem)_1fr_1.5rem] items-center gap-2.5 rounded-lg px-1 py-0.5 hover:bg-surface">
                        <span @class(['truncate text-[13px] font-semibold', 'text-red-700' => $n === 0])>{{ $u->name }}</span>
                        <x-brief.bar :pct="$n * 100 / $maks" :color="$n === 0 ? 'bg-red-700' : ($n >= 5 ? 'bg-navy-700' : 'bg-green-600')" />
                        <b class="text-right text-[13px]">{{ $n }}</b>
                    </a>
                @empty
                    <span class="text-xs text-muted">Belum ada staf di bawah jabatan ini. Hubungi Admin Sekretariat.</span>
                @endforelse
                @if ($kosong)
                    <button type="button" wire:click="ratakan" class="b-btn-outline border-navy-900 text-[13px]">Ratakan: alihkan tugas ke anggota yang kosong</button>
                @endif
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:gap-5">
            <section class="b-card flex flex-col gap-2.5">
                <label class="b-h2" for="arahanTim">Arahan untuk tim</label>
                <textarea id="arahanTim" wire:model="arahanTim" rows="2" class="b-input" placeholder="mis. Prioritaskan berkas mendekati SLA, lapor dengan bukti sebelum 14.30."></textarea>
                @error('arahanTim')<p class="text-xs text-red-700">{{ $message }}</p>@enderror

                <h2 class="b-h2 mt-1">Tugas khusus hari ini</h2>
                @foreach ($baris as $i => $b)
                    <div class="flex flex-col gap-2 rounded-xl border border-line bg-surface/60 p-3" wire:key="r-{{ $i }}">
                        <input wire:model="baris.{{ $i }}.judul" class="b-input" placeholder="Uraian tugas">
                        <div class="grid grid-cols-5 gap-2">
                            <select wire:model="baris.{{ $i }}.pic" class="b-input col-span-3" aria-label="PIC">
                                <option value="">PIC…</option>
                                @foreach ($this->anggota as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                            </select>
                            <input wire:model="baris.{{ $i }}.tenggat" class="b-input col-span-2" placeholder="Tenggat 13.00">
                        </div>
                        @error("baris.$i.pic")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <div class="flex gap-2">
                            <input wire:model="baris.{{ $i }}.output" class="b-input" placeholder="Output (mis. izin terbit)">
                            <button type="button" wire:click="hapusBaris({{ $i }})" class="shrink-0 px-2 text-xs font-bold text-red-700">Hapus</button>
                        </div>
                    </div>
                @endforeach
                <button type="button" wire:click="tambahBaris" class="min-h-10 rounded-xl border border-dashed border-line-strong text-[13px] font-bold text-navy-900">+ Tambah baris tugas</button>
                <button type="button" wire:click="bagikan" class="b-btn-primary h-[50px] text-base">{{ $a ? 'Perbarui & bagikan' : 'Bagikan ke '.$this->anggota->count().' anggota' }}</button>
                @if ($a)<span class="text-xs font-semibold text-green-800">Arahan tim terkirim {{ $a->dikirim_at->format('H.i') }}{{ $a->terlambat ? ' (terlambat)' : '' }}.</span>@endif
            </section>

            @if ($this->khususHariIni->isNotEmpty())
                <section class="b-card flex flex-col gap-2">
                    <h2 class="b-h2">Sudah dibagikan hari ini</h2>
                    @foreach ($this->khususHariIni as $t)
                        <div class="flex items-start justify-between gap-2 border-b border-line pb-2 text-xs last:border-0 last:pb-0">
                            <div><div class="text-sm font-semibold">{{ $t->judul }}</div><div class="text-muted">PIC: {{ $t->picUser?->name }} · tenggat {{ $t->tenggat }}{{ $t->output ? ' · output: '.$t->output : '' }}</div></div>
                            <x-brief.status :tone="$t->status === 'tuntas' ? 'green' : ($t->status === 'dilaporkan' ? 'navy' : 'gray')">{{ \App\Models\Tugas::STATUS[$t->status] }}</x-brief.status>
                        </div>
                    @endforeach
                </section>
            @endif
        </div>
    </x-brief.page>
</div>
