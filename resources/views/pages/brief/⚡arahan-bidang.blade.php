<?php

use App\Models\Arahan;
use App\Models\InstruksiPrioritas;
use App\Models\Tugas;
use App\Services\ArahanService;
use App\Services\TugasService;
use App\Support\Akses;
use App\Support\Jam;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Arahan Bidang')] class extends Component {
    public string $isi = '';
    /** @var array<int, array{judul:string, tenggat:string, output:string}> tugas khusus per jabatan bawahan */
    public array $khusus = [];
    public array $tindakLanjut = [];

    public function mount(): void
    {
        $this->isi = $this->arahan?->isi ?? '';
        foreach ($this->bawahan as $b) {
            $this->khusus[$b->id] = ['judul' => '', 'tenggat' => '11.30', 'output' => ''];
        }
    }

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function arahan(): ?Arahan
    {
        return Arahan::where('tanggal', today()->toDateString())->where('pengirim_jabatan_id', $this->jabatan->id)->first();
    }

    #[Computed]
    public function arahanKadis(): ?Arahan
    {
        return Arahan::where('tanggal', today()->toDateString())->where('tingkat', 'kadis')->first();
    }

    #[Computed]
    public function instruksi()
    {
        return InstruksiPrioritas::where('tujuan_jabatan_id', $this->jabatan->id)
            ->whereHas('arahan', fn ($q) => $q->where('tanggal', today()->toDateString()))->get();
    }

    #[Computed]
    public function bawahan()
    {
        return $this->jabatan->pejabatBawahan()->load('pegawai');
    }

    #[Computed]
    public function tugasHariIni()
    {
        return Tugas::where('tanggal', today()->toDateString())->whereIn('pic_jabatan_id', $this->bawahan->pluck('id'))->whereNull('pic_user_id')->aktif()->get()->groupBy('pic_jabatan_id');
    }

    #[Computed]
    public function riwayat()
    {
        return Arahan::where('pengirim_jabatan_id', $this->jabatan->id)->where('tanggal', '<', today()->toDateString())->with('pengirimUser')->orderByDesc('tanggal')->limit(10)->get();
    }

    public function tanggapi(int $id): void
    {
        $ins = $this->instruksi->firstWhere('id', $id);
        abort_unless($ins, 404);
        app(ArahanService::class)->tanggapi($ins, auth()->user());
        unset($this->instruksi);
        Flux::toast(variant: 'success', text: 'Instruksi ditanggapi '.now()->format('H.i').'.');
    }

    public function tuntaskan(int $id): void
    {
        $ins = $this->instruksi->firstWhere('id', $id);
        abort_unless($ins, 404);
        $this->validate(["tindakLanjut.$id" => 'required|min:5|max:500'], [], ["tindakLanjut.$id" => 'tindak lanjut']);
        app(ArahanService::class)->tuntaskan($ins, $this->tindakLanjut[$id]);
        unset($this->instruksi);
        Flux::toast(variant: 'success', text: 'Tindak lanjut dilaporkan ke Kepala Dinas.');
    }

    public function kirim(): void
    {
        $this->validate([
            'isi' => 'required|min:10|max:1000',
            'khusus.*.judul' => 'nullable|max:250',
            'khusus.*.tenggat' => ['nullable', 'regex:/^\d{2}[.:]\d{2}$/'],
        ], [], ['isi' => 'arahan bidang']);
        $svc = app(TugasService::class);
        $arahan = app(ArahanService::class)->kirim($this->jabatan, auth()->user(), $this->isi, $this->arahanKadis);
        $n = 0;
        foreach ($this->bawahan as $b) {
            $k = $this->khusus[$b->id] ?? null;
            if ($k && filled($k['judul'])) {
                $svc->beriTugas(['judul' => $k['judul'], 'tenggat' => str_replace(':', '.', $k['tenggat'] ?: '14.30'), 'output' => $k['output'] ?: null, 'arahan_id' => $arahan->id], $this->jabatan, auth()->user(), null, $b);
                $this->khusus[$b->id] = ['judul' => '', 'tenggat' => '11.30', 'output' => ''];
                $n++;
            }
        }
        unset($this->arahan, $this->tugasHariIni);
        Flux::toast(variant: 'success', text: 'Arahan bidang terkirim'.($arahan->terlambat ? ' (terlambat)' : ' tepat waktu').($n ? " · $n tugas khusus" : '').'.');
    }
}; ?>

@php
    $a = $this->arahan;
    $batas = \App\Support\Jam::batas('batas_eselon3');
@endphp
<div>
    <x-brief.hero :kicker="\App\Support\Jam::tanggal().' · '.now()->format('H.i')" title="Arahan Bidang"
        :badge="$a ? ($a->terlambat ? 'Terkirim '.$a->dikirim_at->format('H.i').' · terlambat' : 'Tepat waktu ✓') : 'Batas '.\App\Support\Jam::teks('batas_eselon3').' · '.\App\Support\Jam::sisa($batas)"
        :tone="$a ? ($a->terlambat ? 'red' : 'green') : (now()->gt($batas) ? 'red' : 'gold')" />

    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
            @foreach ($this->instruksi as $ins)
                <section class="flex flex-col gap-2 rounded-2xl border-l-4 border-red-700 bg-white p-4 shadow-xs">
                    <span class="b-kicker text-red-700">Instruksi prioritas Kadis · tanggapi ≤ {{ $ins->batas_tanggap_at->format('H.i') }}</span>
                    <span class="text-[15px] font-semibold leading-snug">{{ $ins->isi }}</span>
                    <span class="text-xs text-muted">Tenggat tindak lanjut {{ $ins->tenggat }}</span>
                    @if (! $ins->ditanggapi_at)
                        <button type="button" wire:click="tanggapi({{ $ins->id }})" class="b-btn-danger">SIAP, tindak lanjuti</button>
                    @elseif ($ins->status !== 'tuntas')
                        <div class="rounded-[10px] bg-green-100 px-3 py-2 text-xs font-bold text-green-800">Ditanggapi {{ $ins->ditanggapi_at->format('H.i') }}{{ $ins->tanggapTerlambat() ? ' · terlambat' : '' }} · SIAP ditindaklanjuti ✓</div>
                        <div class="flex gap-2">
                            <input wire:model="tindakLanjut.{{ $ins->id }}" class="b-input" placeholder="Laporkan tindak lanjut, mis. 3 berkas sudah terbit">
                            <button type="button" wire:click="tuntaskan({{ $ins->id }})" class="b-btn-primary shrink-0">Tuntas</button>
                        </div>
                        @error("tindakLanjut.$ins->id")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    @else
                        <div class="rounded-[10px] bg-green-100 px-3 py-2 text-xs font-bold text-green-800">Tuntas {{ $ins->tuntas_at->format('H.i') }} · {{ $ins->tindak_lanjut }}</div>
                    @endif
                </section>
            @endforeach

            <section class="rounded-2xl bg-navy-900 p-4 text-white">
                <span class="b-kicker text-gold-500">Arahan umum Kadis {{ $this->arahanKadis ? '· '.$this->arahanKadis->dikirim_at->format('H.i') : '' }}</span>
                <p class="mt-1 text-sm leading-relaxed">{{ $this->arahanKadis?->isi ?? 'Kepala Dinas belum mengirim arahan umum hari ini.' }}</p>
            </section>

            <section class="b-card flex flex-col gap-2">
                <label class="b-h2" for="isi">Arahan bidang untuk Eselon IV / Ketua Tim</label>
                <textarea id="isi" wire:model="isi" rows="3" class="b-input" placeholder="Turunkan prioritas Kadis dan target bidang menjadi arahan per tim."></textarea>
                @error('isi')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            </section>

            <section class="b-card flex flex-col gap-2.5">
                <div class="flex items-baseline justify-between">
                    <h2 class="b-h2">Turunkan ke Eselon IV / Ketua Tim</h2>
                    <span class="text-xs font-semibold text-muted">{{ $this->bawahan->count() }} jabatan</span>
                </div>
                @forelse ($this->bawahan as $b)
                    @php $tg = $this->tugasHariIni[$b->id] ?? collect(); @endphp
                    <div class="flex flex-col gap-2 rounded-xl border border-line p-3" wire:key="b-{{ $b->id }}">
                        <div class="flex items-baseline justify-between gap-2">
                            <span class="text-sm font-bold">{{ $b->nama_tim ?? $b->nama }}</span>
                            <span class="text-xs font-bold text-green-800">{{ $tg->where('sumber', 'rutin')->count() }} rutin</span>
                        </div>
                        <span class="text-xs text-muted">{{ $b->nama }} · {{ $b->pemegang()?->name ?? 'kosong' }}{{ $b->plhAktif() ? ' (Plh: '.$b->plh?->name.')' : '' }}</span>
                        @foreach ($tg->where('sumber', '!=', 'rutin') as $t)
                            <div class="flex items-center justify-between gap-2 rounded-lg bg-navy-50 px-2.5 py-1.5 text-xs"><span class="font-semibold">+ {{ $t->judul }}</span><span class="text-muted">tenggat {{ $t->tenggat }}</span></div>
                        @endforeach
                        <div class="grid grid-cols-4 gap-2">
                            <input wire:model="khusus.{{ $b->id }}.judul" class="b-input col-span-3" placeholder="Tambah tugas khusus hari ini (opsional)">
                            <input wire:model="khusus.{{ $b->id }}.tenggat" class="b-input" placeholder="11.30" aria-label="Tenggat">
                        </div>
                    </div>
                @empty
                    <span class="text-xs text-muted">Tidak ada Eselon IV / Ketua Tim di bawah jabatan ini. Bagi tugas langsung ke staf lewat menu Bagi Tugas.</span>
                @endforelse
                <span class="text-[11px] text-muted">Tugas rutin sudah terbit otomatis dari setup. Anda cukup menambah tugas khusus hari ini.</span>
            </section>

            <div class="sticky bottom-16 z-10 -mx-4 border-t border-line bg-white px-4 py-3 lg:static lg:mx-0 lg:rounded-2xl lg:border">
                @if ($a)
                    <div class="mb-2 rounded-[10px] bg-green-100 px-3 py-2 text-xs font-semibold text-green-800">Terkirim {{ $a->dikirim_at->format('H.i') }} ke {{ $this->bawahan->count() }} pejabat · {{ $a->terlambat ? 'terlambat' : 'tepat waktu' }}</div>
                @endif
                <button type="button" wire:click="kirim" class="b-btn-navy h-[50px] w-full text-base">{{ $a ? 'Perbarui Arahan Bidang' : 'Kirim ke Eselon IV / Ketua Tim' }}</button>
            </div>
        </div>

        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Riwayat arahan bidang</h2>
                <span class="b-sub">Melekat pada jabatan — dapat dilihat pejabat berikutnya.</span>
                @forelse ($this->riwayat as $r)
                    <div class="border-b border-line py-2 text-xs last:border-0">
                        <div class="flex items-center justify-between font-semibold"><span>{{ $r->tanggal->translatedFormat('D, j M') }} · {{ $r->dikirim_at->format('H.i') }}</span>
                            <x-brief.status :tone="$r->terlambat ? 'red' : 'green'">{{ $r->terlambat ? 'terlambat' : 'tepat' }}</x-brief.status></div>
                        <p class="mt-0.5 text-muted">{{ \Illuminate\Support\Str::limit($r->isi, 110) }}</p>
                        <p class="text-[11px] text-muted">oleh {{ $r->pengirimUser?->name ?? '—' }}</p>
                    </div>
                @empty
                    <span class="text-xs text-muted">Belum ada riwayat.</span>
                @endforelse
            </section>
        </div>
    </x-brief.page>
</div>
