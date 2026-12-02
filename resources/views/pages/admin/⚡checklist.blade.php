<?php

use App\Models\ChecklistItem;
use App\Models\Jabatan;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Checklist Pendukung')] class extends Component {
    public ?int $jabatanId = null;
    public string $uraian = '';
    public string $batas = '08.00';

    public function mount(): void
    {
        $this->jabatanId = $this->jabatans->first()?->id;
    }

    #[Computed]
    public function jabatans()
    {
        return Jabatan::where('jenjang', 'pendukung')->orderBy('urutan')->get();
    }

    #[Computed]
    public function items()
    {
        return ChecklistItem::where('jabatan_id', $this->jabatanId)->orderBy('urutan')->get();
    }

    public function tambah(): void
    {
        $this->validate(['uraian' => 'required|max:200', 'batas' => ['required', 'regex:/^\d{2}[.:]\d{2}$/'], 'jabatanId' => 'required|exists:jabatans,id']);
        ChecklistItem::create(['jabatan_id' => $this->jabatanId, 'uraian' => $this->uraian, 'batas' => str_replace(':', '.', $this->batas), 'urutan' => $this->items->count()]);
        $this->reset('uraian');
        unset($this->items);
    }

    public function toggle(int $id): void
    {
        $i = ChecklistItem::findOrFail($id);
        $i->update(['aktif' => ! $i->aktif]);
        unset($this->items);
    }

    public function hapus(int $id): void
    {
        ChecklistItem::findOrFail($id)->delete();
        unset($this->items);
        Flux::toast(text: 'Butir dihapus.');
    }
}; ?>

<div>
    <x-brief.hero kicker="Satpam, cleaning service, pengemudi" title="Checklist Tim Pendukung" />
    <x-brief.page class="lg:max-w-3xl">
        <div class="flex gap-1.5 overflow-x-auto">
            @foreach ($this->jabatans as $j)
                <button wire:click="$set('jabatanId', {{ $j->id }})" @class(['b-pill shrink-0', 'b-pill-on' => $jabatanId === $j->id, 'b-pill-off' => $jabatanId !== $j->id])>{{ $j->nama }}</button>
            @endforeach
        </div>
        <section class="b-card flex flex-col gap-2">
            @foreach ($this->items as $i)
                <div class="flex items-center gap-3 border-b border-line py-2 last:border-0" wire:key="c-{{ $i->id }}">
                    <span @class(['flex-1 text-sm', 'line-through text-muted' => ! $i->aktif])>{{ $i->uraian }}</span>
                    <span class="text-xs text-muted">sebelum {{ $i->batas }}</span>
                    <button wire:click="toggle({{ $i->id }})" class="text-xs font-bold text-navy-700">{{ $i->aktif ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                    <button wire:click="hapus({{ $i->id }})" wire:confirm="Hapus butir ini?" class="text-xs font-bold text-red-700">Hapus</button>
                </div>
            @endforeach
            <form wire:submit="tambah" class="mt-2 grid grid-cols-[1fr_6rem_auto] gap-2">
                <input wire:model="uraian" class="b-input" placeholder="Butir checklist baru">
                <input wire:model="batas" class="b-input" placeholder="08.00">
                <button class="b-btn-primary">Tambah</button>
            </form>
            @error('uraian')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
        </section>
    </x-brief.page>
</div>
