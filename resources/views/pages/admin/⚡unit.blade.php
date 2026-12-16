<?php

use App\Models\AuditLog;
use App\Models\Unit;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Master Unit Kerja')] class extends Component {
    public bool $sheet = false;
    public ?int $editId = null;
    public array $form = [];

    #[Computed]
    public function units()
    {
        $units = Unit::withCount('jabatans')->orderBy('urutan')->get();
        $per = $units->keyBy('id');
        foreach ($units as $u) {
            $u->setRelation('parent', $per->get($u->parent_id));
            $lvl = 0;
            $dilihat = [$u->id => true];
            for ($p = $per->get($u->parent_id); $p && ! isset($dilihat[$p->id]); $p = $per->get($p->parent_id)) {
                $dilihat[$p->id] = true;
                $lvl++;
            }
            $u->lvl = $lvl;
        }

        return $units;
    }

    public function baru(): void
    {
        $this->editId = null;
        $this->form = ['nama' => '', 'singkatan' => '', 'jenis' => 'tim', 'parent_id' => '', 'urutan' => (Unit::max('urutan') ?? 0) + 1];
        $this->sheet = true;
    }

    public function ubah(int $id): void
    {
        $u = Unit::findOrFail($id);
        $this->editId = $id;
        $this->form = $u->only(['nama', 'singkatan', 'jenis', 'parent_id', 'urutan']);
        $this->sheet = true;
    }

    public function simpan(): void
    {
        $d = $this->validate([
            'form.nama' => 'required|max:150', 'form.singkatan' => 'nullable|max:40',
            'form.jenis' => ['required', Rule::in(array_keys(Unit::JENIS))],
            'form.parent_id' => ['nullable', 'exists:units,id', Rule::notIn([$this->editId])], 'form.urutan' => 'integer|min:0',
        ], [], ['form.nama' => 'nama unit'])['form'];
        $d['parent_id'] = $d['parent_id'] ?: null;
        $u = $this->editId ? Unit::findOrFail($this->editId) : new Unit;
        if ($u->exists && $u->akanSiklus($d['parent_id'] ? (int) $d['parent_id'] : null)) {
            $this->addError('form.parent_id', 'Unit induk tidak boleh unit ini sendiri atau sub-unitnya.');

            return;
        }
        $u->fill($d)->save();
        AuditLog::catat($this->editId ? 'ubah_unit' : 'tambah_unit', $u);
        $this->sheet = false;
        unset($this->units);
        Flux::toast(variant: 'success', text: 'Unit disimpan.');
    }

    public function hapus(int $id): void
    {
        $u = Unit::withCount('jabatans', 'children')->findOrFail($id);
        if ($u->jabatans_count || $u->children_count) {
            Flux::toast(variant: 'warning', text: 'Unit masih memiliki jabatan atau sub-unit.');

            return;
        }
        AuditLog::catat('hapus_unit', $u, $u->toArray());
        $u->delete();
        unset($this->units);
        Flux::toast(text: 'Unit dihapus.');
    }
}; ?>

<div>
    <x-brief.hero kicker="Master data · hierarki organisasi" title="Unit Kerja">
        <x-slot:aksi><button wire:click="baru" class="b-btn-gold min-h-10 shrink-0">+ Tambah</button></x-slot:aksi>
    </x-brief.hero>
    <x-brief.page>
        <section class="overflow-x-auto rounded-2xl border border-line bg-white">
            <table class="b-table min-w-[640px]">
                <thead><tr><th>Unit</th><th>Jenis</th><th>Induk</th><th class="text-right">Jabatan</th><th></th></tr></thead>
                <tbody>
                    @foreach ($this->units as $u)
                        @php $lvl = $u->lvl; @endphp
                        <tr wire:key="u-{{ $u->id }}">
                            <td><span style="padding-left: {{ $lvl * 18 }}px" class="font-semibold">{{ $lvl ? '└ ' : '' }}{{ $u->nama }}</span> <span class="text-xs text-muted">{{ $u->singkatan }}</span></td>
                            <td class="text-xs">{{ \App\Models\Unit::JENIS[$u->jenis] ?? $u->jenis }}</td>
                            <td class="text-xs">{{ $u->parent?->nama ?? '—' }}</td>
                            <td class="text-right">{{ $u->jabatans_count }}</td>
                            <td class="text-right whitespace-nowrap"><button wire:click="ubah({{ $u->id }})" class="text-xs font-bold text-green-600">Ubah</button>
                                <button wire:click="hapus({{ $u->id }})" wire:confirm="Hapus unit ini?" class="ms-2 text-xs font-bold text-red-700">Hapus</button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    </x-brief.page>
    <x-brief.sheet show="sheet" :judul="$editId ? 'Ubah unit' : 'Tambah unit'">
        <form wire:submit="simpan" class="grid gap-3">
            <div><label class="b-label">Nama unit</label><input wire:model="form.nama" class="b-input">@error('form.nama')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div class="grid grid-cols-2 gap-2"><div><label class="b-label">Singkatan</label><input wire:model="form.singkatan" class="b-input"></div>
                <div><label class="b-label">Jenis</label><select wire:model="form.jenis" class="b-input">@foreach (\App\Models\Unit::JENIS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div></div>
            <div><label class="b-label">Unit induk</label><select wire:model="form.parent_id" class="b-input"><option value="">—</option>@foreach ($this->units as $u)<option value="{{ $u->id }}">{{ $u->nama }}</option>@endforeach</select>@error('form.parent_id')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">Urutan</label><input type="number" wire:model="form.urutan" class="b-input"></div>
            <div class="grid grid-cols-2 gap-2"><button type="button" @click="open = false" class="b-btn-outline">Batal</button><button class="b-btn-primary">Simpan</button></div>
        </form>
    </x-brief.sheet>
</div>
