<?php

use App\Models\Notifikasi;
use App\Models\PesanLangsung;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Pesan & Notifikasi')] class extends Component {
    #[Url]
    public string $tab = 'pesan';
    public array $catatan = [];

    #[Computed]
    public function pesan()
    {
        return PesanLangsung::masuk()->with('pengirimJabatan', 'pengirimUser', 'penerimaJabatan', 'penerimaUser', 'tembusan')->latest()->limit(50)->get();
    }

    #[Computed]
    public function notifikasi()
    {
        return Notifikasi::milikSaya()->latest()->limit(60)->get();
    }

    #[Computed]
    public function terkirim()
    {
        $jab = Akses::jabatan();

        return $jab ? PesanLangsung::where('pengirim_jabatan_id', $jab->id)->with('penerimaJabatan', 'penerimaUser', 'pengirimUser')->latest()->limit(50)->get() : collect();
    }

    public function updatedTab(): void
    {
        $this->tandaiDibaca();
    }

    public function mount(): void
    {
        $this->tandaiDibaca();
    }

    protected function tandaiDibaca(): void
    {
        if ($this->tab === 'pesan') {
            PesanLangsung::masuk()->whereNull('dibaca_at')->update(['dibaca_at' => now()]);
        } elseif ($this->tab === 'notifikasi') {
            Notifikasi::milikSaya()->whereNull('dibaca_at')->update(['dibaca_at' => now()]);
        }
    }

    public function selesai(int $id): void
    {
        $p = PesanLangsung::masuk()->findOrFail($id);
        $this->validate(["catatan.$id" => 'required|min:5|max:1000'], [], ["catatan.$id" => 'catatan hasil']);
        $p->update(['selesai_at' => now(), 'catatan_selesai' => $this->catatan[$id]]);
        Notifikasi::kirim($p->pengirimJabatan, null, 'Dialog kinerja selesai', ($p->konteks ?? '').': '.$this->catatan[$id], route('pesan', ['tab' => 'terkirim']), 'dialog');
        unset($this->pesan);
        Flux::toast(variant: 'success', text: 'Hasil dialog kinerja dicatat.');
    }
}; ?>

@php
    $tone = ['teguran' => 'red', 'arahan' => 'navy', 'dialog' => 'gold', 'undangan' => 'gold'];
    $jab = \App\Support\Akses::jabatan();
@endphp
<div>
    <x-brief.hero kicker="Pesan langsung, teguran, undangan, dan pengingat" title="Pesan & Notifikasi">
        <x-brief.tabs :tabs="array_filter(['pesan' => 'Pesan', 'notifikasi' => 'Notifikasi', 'terkirim' => \App\Support\Akses::isPejabat() ? 'Terkirim' : null])" :active="$tab" />
    </x-brief.hero>
    <x-brief.page class="lg:max-w-4xl">
        @if ($tab === 'pesan')
            @forelse ($this->pesan as $p)
                @php $tembusan = $jab && $p->tembusan_jabatan_id === $jab->id && $p->penerima_jabatan_id !== $jab->id; @endphp
                <section class="b-card flex flex-col gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-brief.status :tone="$tone[$p->jenis] ?? 'gray'">{{ \App\Models\PesanLangsung::JENIS[$p->jenis] }}</x-brief.status>
                        @if ($tembusan)<x-brief.status>Tembusan · untuk {{ $p->penerimaNama() }}</x-brief.status>@endif
                        @if ($p->penerima_jabatan_id && ! $tembusan)<x-brief.status tone="navy">Untuk jabatan {{ $p->penerimaJabatan?->nama }}</x-brief.status>@endif
                        <span class="ms-auto text-xs text-muted">{{ $p->created_at->translatedFormat('j M Y · H.i') }}</span>
                    </div>
                    <span class="text-xs font-semibold text-muted">Dari {{ $p->pengirimJabatan?->nama ?? 'BRIEF' }}{{ $p->pengirimUser ? ' ('.$p->pengirimUser->name.')' : '' }}{{ $p->konteks ? ' · '.$p->konteks : '' }}</span>
                    <p class="whitespace-pre-line text-sm leading-relaxed">{{ $p->isi }}</p>
                    @if ($p->jenis === 'dialog' && $jab && $p->penerima_jabatan_id === $jab->id)
                        @if ($p->selesai_at)
                            <div class="rounded-[10px] bg-green-100 px-3 py-2 text-xs text-green-800"><b>Selesai {{ $p->selesai_at->translatedFormat('j M') }}:</b> {{ $p->catatan_selesai }}</div>
                        @else
                            <div class="flex flex-col gap-2 rounded-xl bg-gold-50 p-3">
                                <span class="text-xs font-bold text-gold-800">Tenggat {{ $p->tenggat?->translatedFormat('j M Y') }}</span>
                                <textarea wire:model="catatan.{{ $p->id }}" rows="2" class="b-input" placeholder="Catat penyebab dan rencana perbaikan hasil dialog"></textarea>
                                @error("catatan.$p->id")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                                <button wire:click="selesai({{ $p->id }})" class="b-btn-primary w-fit">Tandai dialog selesai</button>
                            </div>
                        @endif
                    @endif
                </section>
            @empty
                <x-brief.kosong judul="Belum ada pesan">Pesan langsung, teguran, dan undangan pembinaan akan muncul di sini.</x-brief.kosong>
            @endforelse
            @if (\App\Support\Akses::isPejabat())
                <p class="text-[11px] text-muted">Pesan yang ditujukan ke jabatan tetap tersimpan pada jabatan, sehingga terbaca oleh pejabat berikutnya.</p>
            @endif
        @elseif ($tab === 'notifikasi')
            <section class="b-card flex flex-col">
                @forelse ($this->notifikasi as $n)
                    <a href="{{ $n->url ?? '#' }}" @if ($n->url) wire:navigate @endif class="flex gap-3 border-b border-line py-2.5 last:border-0">
                        <span @class(['mt-1.5 size-2 shrink-0 rounded-full', 'bg-gold-500' => ! $n->dibaca_at, 'bg-line' => $n->dibaca_at])></span>
                        <div class="flex min-w-0 flex-col"><span class="text-sm font-semibold">{{ $n->judul }}</span><span class="text-xs text-muted">{{ $n->isi }}</span></div>
                        <span class="ms-auto shrink-0 text-[11px] text-muted">{{ $n->created_at->diffForHumans() }}</span>
                    </a>
                @empty
                    <span class="py-6 text-center text-sm text-muted">Belum ada notifikasi.</span>
                @endforelse
            </section>
        @else
            @forelse ($this->terkirim as $p)
                <section class="b-card flex flex-col gap-1.5">
                    <div class="flex items-center gap-2"><x-brief.status :tone="$tone[$p->jenis] ?? 'gray'">{{ \App\Models\PesanLangsung::JENIS[$p->jenis] }}</x-brief.status>
                        <span class="text-xs font-semibold">kepada {{ $p->penerimaNama() }}</span><span class="ms-auto text-xs text-muted">{{ $p->created_at->translatedFormat('j M · H.i') }}</span></div>
                    <p class="text-[13px]">{{ $p->isi }}</p>
                    <span class="text-[11px] text-muted">Dikirim oleh {{ $p->pengirimUser?->name }} · {{ $p->dibaca_at ? 'dibaca '.$p->dibaca_at->translatedFormat('j M H.i') : 'belum dibaca' }}{{ $p->selesai_at ? ' · selesai: '.$p->catatan_selesai : '' }}</span>
                </section>
            @empty
                <x-brief.kosong judul="Belum ada pesan terkirim">Teguran, arahan, dan undangan yang dikirim jabatan ini tercatat di sini.</x-brief.kosong>
            @endforelse
        @endif
    </x-brief.page>
</div>
