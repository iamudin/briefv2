<?php

use App\Models\DisposisiSurat;
use App\Models\SuratMasuk;
use App\Services\EArsipService;
use App\Support\Akses;
use Illuminate\Support\Collection;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('E-Arsip')] class extends Component {
    use WithPagination;

    #[Url]
    public string $tab = 'todo';

    #[Url]
    public string $cari = '';

    public function updating($name): void
    {
        if (in_array($name, ['tab', 'cari'], true)) {
            $this->resetPage();
        }
    }

    /**
     * ID surat beserta keterangan tindakan untuk pengguna.
     *
     * @return Collection<int, string> surat_masuk_id => keterangan
     */
    private function konteks(bool $todo): Collection
    {
        $user = auth()->user();
        $jab = Akses::jabatan();
        $ids = collect();

        if ($jab) {
            SuratMasuk::where('verifikator_jabatan_id', $jab->id)
                ->when($todo, fn ($q) => $q->whereNull('paraf_at'), fn ($q) => $q->whereNotNull('paraf_at'))
                ->pluck('id')->each(fn ($id) => $ids[$id] = $todo ? 'Perlu paraf' : 'Sudah diparaf');
        }

        if (EArsipService::isKadis($jab)) {
            SuratMasuk::whereNotNull('paraf_at')
                ->when($todo, fn ($q) => $q->whereNull('disposisi_at'), fn ($q) => $q->whereNotNull('disposisi_at'))
                ->pluck('id')->each(fn ($id) => $ids[$id] ??= $todo ? 'Perlu disposisi' : 'Sudah didisposisi');
        }

        DisposisiSurat::masuk($user, $jab)
            ->when($todo, fn ($q) => $q->whereNull('selesai_at'), fn ($q) => $q->whereNotNull('selesai_at'))
            ->get(['surat_masuk_id', 'dibaca_at'])
            ->each(fn ($d) => $ids[$d->surat_masuk_id] ??= $todo ? ($d->dibaca_at ? 'Tindak lanjuti disposisi' : 'Disposisi baru') : 'Disposisi selesai');

        // Operator surat: surat yang diinput (sendiri / rekan sejabatan) — dalam proses hingga didisposisi
        if ($user->isOperatorSurat()) {
            SuratMasuk::where(fn ($w) => $w->where('operator_user_id', $user->id)->when($user->jabatan_id, fn ($q) => $q->orWhere('operator_jabatan_id', $user->jabatan_id)))
                ->when($todo, fn ($q) => $q->whereNull('disposisi_at'), fn ($q) => $q->whereNotNull('disposisi_at'))
                ->pluck('id')->each(fn ($id) => $ids[$id] ??= $todo ? 'Dalam proses' : 'Selesai diproses');
        }

        return $ids;
    }

    public function with(): array
    {
        $user = auth()->user();
        $jab = Akses::jabatan();
        $konteks = $this->konteks($this->tab !== 'riwayat');
        $cari = trim($this->cari);

        $surat = SuratMasuk::whereIn('id', $konteks->keys())
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('pengirim', 'like', "%{$cari}%")
                ->orWhere('nomor_surat', 'like', "%{$cari}%")
                ->orWhere('no_agenda', 'like', "%{$cari}%")
                ->orWhere('perihal', 'like', "%{$cari}%")))
            ->with(['disposisi.keJabatan', 'disposisi.keUser', 'disposisi.whatsappPesan', 'whatsappPesan', 'verifikatorJabatan'])
            ->latest('tanggal_terima')->latest('id')
            ->paginate(12);

        return [
            'surat' => $surat,
            'konteks' => $konteks,
            'milikSaya' => DisposisiSurat::masuk($user, $jab)->whereIn('surat_masuk_id', $surat->pluck('id'))->latest('id')->get()->keyBy('surat_masuk_id'),
            'bolehInput' => Akses::boleh('earsip-input'),
            'jumlahTodo' => $this->tab === 'riwayat' ? $this->konteks(true)->count() : $konteks->count(),
        ];
    }
}; ?>

<div>
    <x-brief.hero kicker="Surat masuk & disposisi berjenjang" title="E-Arsip">
        @if ($bolehInput)
            <x-slot:aksi><a href="{{ route('arsip.create') }}" wire:navigate class="b-btn-gold min-h-10 shrink-0"><flux:icon name="plus" class="size-4" /> Input surat</a></x-slot:aksi>
        @endif
        <x-brief.tabs :tabs="['todo' => 'Perlu tindakan'.($jumlahTodo ? ' ('.$jumlahTodo.')' : ''), 'riwayat' => 'Riwayat']" :active="$tab === 'riwayat' ? 'riwayat' : 'todo'" />
    </x-brief.hero>

    <x-brief.page class="lg:max-w-5xl">
        <input type="search" wire:model.live.debounce.300ms="cari" class="b-input" placeholder="Cari pengirim, nomor surat, no. agenda, atau perihal…" aria-label="Cari surat">

        @forelse ($surat as $s)
            @php $mine = $milikSaya->get($s->id); @endphp
            <a href="{{ route('arsip.show', $s) }}" wire:navigate wire:key="s-{{ $s->id }}" class="b-card flex flex-col gap-2 !p-3.5 hover:border-navy-300 lg:!p-4">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex min-w-0 flex-col gap-1">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-mono text-[11px] font-bold text-navy-900">{{ $s->no_agenda }}</span>
                            <x-brief.status :tone="$s->sifatTone()">{{ $s->sifatLabel() }}</x-brief.status>
                            <span class="text-[11px] text-muted">Diterima {{ $s->tanggal_terima->translatedFormat('d M Y') }}</span>
                        </div>
                        <div class="truncate text-sm font-bold">{{ $s->pengirim }}</div>
                        <p class="text-[13px] text-ink">{{ str($s->perihal)->limit(140) }}</p>
                        <div class="text-[11px] text-muted">No. {{ $s->nomor_surat }} · {{ $s->tanggal_surat->translatedFormat('d M Y') }}</div>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-1">
                        <x-brief.status :tone="$tab !== 'riwayat' && ! in_array($konteks[$s->id] ?? '', ['Dalam proses'], true) ? 'red' : 'gray'">{{ $konteks[$s->id] ?? '' }}</x-brief.status>
                        @if ($mine)
                            <x-brief.status :tone="$mine->statusTone()">{{ $mine->statusLabel() }}</x-brief.status>
                        @else
                            <x-brief.status :tone="$s->tahapTone()">{{ $s->tahapLabel() }}</x-brief.status>
                        @endif
                    </div>
                </div>
                @if ($s->whatsappPesan->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-1 border-t border-line pt-2">
                        <x-brief.wa :pesan="$s->whatsappUntuk('arsip_paraf')" :label="'Paraf '.($s->verifikatorJabatan?->nama ?? '')" ringkas />
                        <x-brief.wa :pesan="$s->whatsappUntuk('arsip_kadis')" label="Kadis" ringkas />
                        <span class="text-[10px] text-muted">Notifikasi WA paraf{{ $s->paraf_at ? ' & Kadis' : '' }}</span>
                    </div>
                @endif
                @if ($s->disposisi_at && $s->disposisi->isNotEmpty())
                    <div class="flex flex-wrap items-center gap-1 border-t border-line pt-2">
                        <span class="text-[10px] text-muted">Disposisi:</span>
                        @foreach ($s->disposisi->whereNull('parent_id') as $d)
                            <span class="inline-flex items-center gap-0.5"><x-brief.status :tone="$d->statusTone()">{{ $d->penerimaNama() }}</x-brief.status><x-brief.wa :pesan="$d->whatsappUntuk()" ringkas /></span>
                        @endforeach
                    </div>
                @endif
            </a>
        @empty
            <x-brief.kosong icon="archive-box" :judul="$tab === 'riwayat' ? 'Belum ada riwayat surat' : 'Tidak ada surat yang menunggu'">
                {{ $tab === 'riwayat' ? 'Surat yang sudah Anda tindak lanjuti akan tampil di sini.' : 'Surat yang perlu paraf, disposisi, atau tindak lanjut Anda akan tampil di sini.' }}
            </x-brief.kosong>
        @endforelse

        {{ $surat->links(data: ['scrollTo' => false]) }}
    </x-brief.page>
</div>
