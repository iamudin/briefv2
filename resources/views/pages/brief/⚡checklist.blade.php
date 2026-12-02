<?php

use App\Models\ChecklistCentang;
use App\Models\ChecklistItem;
use App\Models\PesanPendukung;
use App\Models\Siap;
use App\Support\Akses;
use App\Support\Geo;
use App\Support\Jam;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Checklist Tim Pendukung')] class extends Component {
    #[Computed]
    public function items()
    {
        return ChecklistItem::where('jabatan_id', Akses::jabatan()->id)->where('aktif', true)->orderBy('urutan')->get();
    }

    #[Computed]
    public function centang()
    {
        return ChecklistCentang::where('user_id', auth()->id())->where('tanggal', today()->toDateString())->get()->keyBy('checklist_item_id');
    }

    #[Computed]
    public function siap(): ?Siap
    {
        return Siap::where('user_id', auth()->id())->where('tanggal', today()->toDateString())->with('lokasiKerja')->first();
    }

    #[Computed]
    public function pesan()
    {
        return PesanPendukung::where('tanggal', today()->toDateString())->latest()->with('pengirimJabatan')->get();
    }

    public function konfirmasiSiap(?float $lat = null, ?float $lng = null, ?int $akurasi = null): void
    {
        if ($this->siap) {
            return;
        }
        Siap::create([
            'user_id' => auth()->id(), 'jabatan_id' => Akses::jabatan()->id, 'tanggal' => today()->toDateString(), 'waktu' => now(),
            'lat' => $lat, 'lng' => $lng, 'akurasi_m' => $akurasi, 'terlambat' => now()->gt(Jam::batas('batas_siap')),
        ] + Geo::cek($lat, $lng));
        unset($this->siap);
        Flux::toast(variant: 'success', text: 'SIAP tercatat pukul '.now()->format('H.i').'.');
    }

    public function toggle(int $id): void
    {
        abort_unless($this->items->firstWhere('id', $id), 404);
        if (! $this->siap) {
            Flux::toast(variant: 'warning', text: 'Tekan SIAP terlebih dahulu.');

            return;
        }
        $ada = $this->centang[$id] ?? null;
        $ada ? $ada->delete() : ChecklistCentang::create(['checklist_item_id' => $id, 'user_id' => auth()->id(), 'tanggal' => today()->toDateString(), 'dicentang_at' => now()]);
        unset($this->centang);
    }
}; ?>

@php
    $n = $this->centang->count();
    $total = $this->items->count();
@endphp
<div x-data="briefLokasi()">
    <x-brief.hero :kicker="\App\Support\Jam::tanggal()" title="Checklist Harian" :badge="$n.'/'.$total.' selesai'" :tone="$n === $total && $total ? 'green' : 'gold'" />

    <x-brief.page class="lg:max-w-4xl">
        @if ($this->siap)
            <div class="flex items-center gap-2 rounded-xl bg-green-100 px-3.5 py-2.5 text-[13px] font-semibold text-green-800">
                <flux:icon name="check-circle" class="size-5" /> SIAP {{ $this->siap->waktu->format('H.i') }} · {{ $this->siap->lokasiTeks() }}
            </div>
        @else
            <button type="button" class="h-[54px] rounded-[14px] bg-gold-500 text-lg font-extrabold tracking-[3px] text-navy-900"
                @click="let p = await ambil(); $wire.konfirmasiSiap(p?.lat ?? null, p?.lng ?? null, p?.akurasi ?? null)">
                <span x-show="status !== 'mencari'">SIAP</span><span x-show="status === 'mencari'" x-cloak class="text-sm tracking-normal">Membaca lokasi…</span>
            </button>
        @endif

        @foreach ($this->pesan as $p)
            <section class="flex flex-col gap-1 rounded-2xl bg-navy-900 p-4 text-white">
                <span class="b-kicker text-gold-500">Pesan {{ $p->pengirimJabatan?->nama ?? 'pimpinan' }}</span>
                <span class="text-[15px] font-medium leading-relaxed">{{ $p->isi }}</span>
            </section>
        @endforeach

        <section class="b-card flex flex-col gap-2.5">
            <div class="flex items-baseline justify-between"><h2 class="b-h2">Tugas hari ini</h2><span class="text-xs font-bold text-green-800">{{ $n }}/{{ $total }} selesai</span></div>
            @forelse ($this->items as $it)
                @php $on = isset($this->centang[$it->id]); @endphp
                <button type="button" wire:click="toggle({{ $it->id }})" aria-pressed="{{ $on ? 'true' : 'false' }}"
                    @class(['flex min-h-14 items-center gap-3 rounded-xl border px-3 py-2.5 text-left', 'border-line bg-green-50' => $on, 'border-line bg-white' => ! $on])>
                    <span @class(['flex size-7 shrink-0 items-center justify-center rounded-lg border-2 text-white', 'border-green-600 bg-green-600' => $on, 'border-[#9AA4B2]' => ! $on])><flux:icon name="check" variant="micro" class="size-4" /></span>
                    <span class="flex flex-1 flex-col">
                        <span class="text-[15px] font-semibold">{{ $it->uraian }}</span>
                        <span class="text-xs text-muted">Sebelum {{ $it->batas }} @if ($on) · dicentang {{ $this->centang[$it->id]->dicentang_at->format('H.i') }} @endif</span>
                    </span>
                </button>
            @empty
                <x-brief.kosong judul="Checklist belum diatur">Admin Sekretariat mengatur checklist per peran di menu Master Data.</x-brief.kosong>
            @endforelse
            <span class="text-[11px] text-muted">Setiap centang langsung tercatat sebagai laporan harian Anda.</span>
        </section>
    </x-brief.page>
</div>
