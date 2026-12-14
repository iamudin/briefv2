<?php

use App\Enums\Jenjang;
use App\Models\AuditLog;
use App\Models\Jabatan;
use App\Models\Notifikasi;
use App\Models\Unit;
use App\Models\User;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Master Jabatan')] class extends Component {
    #[Url]
    public string $jenjang = '';
    public string $cari = '';
    public bool $sheet = false;
    public ?int $editId = null;
    public array $form = [];

    #[Computed]
    public function list()
    {
        return Jabatan::with('unit', 'atasan', 'pegawai', 'plh')->withCount(['tupoksi' => fn ($q) => $q->where('status', 'aktif')])
            ->when($this->jenjang, fn ($q) => $q->where('jenjang', $this->jenjang))
            ->when($this->cari, fn ($q) => $q->where('nama', 'like', "%{$this->cari}%"))
            ->orderBy('urutan')->get()->groupBy(fn ($j) => $j->unit->nama);
    }

    #[Computed]
    public function opsiAtasan()
    {
        return Jabatan::whereIn('jenjang', ['kadis', 'eselon3', 'jf_madya', 'eselon4', 'jf_muda'])->where('aktif', true)->orderBy('urutan')->get(['id', 'nama']);
    }

    public function baru(): void
    {
        $this->editId = null;
        $this->form = ['nama' => '', 'kode' => '', 'jenjang' => 'staf', 'eselon' => '', 'unit_id' => '', 'atasan_id' => '', 'nama_tim' => '', 'urutan' => (Jabatan::max('urutan') ?? 0) + 1, 'aktif' => true, 'plh_user_id' => '', 'plh_mulai' => '', 'plh_sampai' => ''];
        $this->resetValidation();
        $this->sheet = true;
    }

    public function ubah(int $id): void
    {
        $j = Jabatan::findOrFail($id);
        $this->editId = $id;
        $this->form = ['nama' => $j->nama, 'kode' => $j->kode, 'jenjang' => $j->jenjang->value, 'eselon' => $j->eselon, 'unit_id' => $j->unit_id, 'atasan_id' => $j->atasan_id,
            'nama_tim' => $j->nama_tim, 'urutan' => $j->urutan, 'aktif' => $j->aktif, 'plh_user_id' => $j->plh_user_id, 'plh_mulai' => $j->plh_mulai?->toDateString(), 'plh_sampai' => $j->plh_sampai?->toDateString()];
        $this->resetValidation();
        $this->sheet = true;
    }

    public function simpan(): void
    {
        $d = $this->validate([
            'form.nama' => 'required|max:150',
            'form.kode' => ['nullable', 'max:40', Rule::unique('jabatans', 'kode')->ignore($this->editId)],
            'form.jenjang' => ['required', Rule::enum(Jenjang::class)],
            'form.eselon' => 'nullable|max:10',
            'form.unit_id' => 'required|exists:units,id',
            'form.atasan_id' => ['nullable', 'exists:jabatans,id', Rule::notIn([$this->editId])],
            'form.nama_tim' => 'nullable|max:120',
            'form.urutan' => 'integer|min:0',
            'form.aktif' => 'boolean',
            'form.plh_user_id' => 'nullable|exists:users,id',
            'form.plh_mulai' => 'nullable|date|required_with:form.plh_user_id',
            'form.plh_sampai' => 'nullable|date|after_or_equal:form.plh_mulai',
        ], [], ['form.nama' => 'nama jabatan', 'form.unit_id' => 'unit', 'form.atasan_id' => 'atasan', 'form.plh_mulai' => 'mulai Plh'])['form'];
        if ($d['jenjang'] !== 'kadis' && empty($d['atasan_id'])) {
            $this->addError('form.atasan_id', 'Atasan wajib diisi kecuali Kepala Dinas.');

            return;
        }
        if ($this->editId && ! $d['aktif'] && User::where('jabatan_id', $this->editId)->where('aktif', true)->exists()) {
            $this->addError('form.aktif', 'Lepaskan pemegang jabatan terlebih dahulu sebelum menonaktifkan.');

            return;
        }
        foreach (['kode', 'eselon', 'atasan_id', 'nama_tim', 'plh_user_id', 'plh_mulai', 'plh_sampai'] as $k) {
            $d[$k] = $d[$k] ?: null;
        }
        $j = $this->editId ? Jabatan::findOrFail($this->editId) : new Jabatan;
        $plhBaru = $d['plh_user_id'] && $d['plh_user_id'] !== $j->plh_user_id;
        $j->fill($d)->save();
        if ($plhBaru) {
            Notifikasi::kirim(null, User::find($d['plh_user_id']), 'Penugasan Plh', 'Anda ditugaskan sebagai Plh '.$j->nama.' '.\Illuminate\Support\Carbon::parse($d['plh_mulai'])->translatedFormat('j M').($d['plh_sampai'] ? ' s.d. '.\Illuminate\Support\Carbon::parse($d['plh_sampai'])->translatedFormat('j M Y') : '').'. Pilih jabatan di menu samping.', route('beranda'), 'plh');
        }
        AuditLog::catat($this->editId ? 'ubah_jabatan' : 'tambah_jabatan', $j);
        $this->sheet = false;
        unset($this->list);
        Flux::toast(variant: 'success', text: 'Jabatan disimpan.');
    }
}; ?>

<div>
    <x-brief.hero kicker="Master data · struktur & rantai arahan" title="Jabatan">
        <x-slot:aksi><button wire:click="baru" class="b-btn-gold min-h-10 shrink-0">+ Tambah</button></x-slot:aksi>
    </x-brief.hero>
    <x-brief.page>
        <div class="grid gap-2 lg:grid-cols-[1fr_16rem]">
            <input wire:model.live.debounce.300ms="cari" class="b-input" placeholder="Cari nama jabatan">
            <select wire:model.live="jenjang" class="b-input"><option value="">Semua jenjang</option>@foreach (\App\Enums\Jenjang::options() as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
        </div>
        <p class="text-xs text-muted">Data yang melekat pada pejabat (tupoksi, arahan, instruksi, verifikasi, teguran, pesan) disimpan pada <b>jabatan</b>, sehingga tetap terlihat oleh pejabat berikutnya. Data staf (SIAP, tugas, laporan) melekat pada pegawai.</p>
        @foreach ($this->list as $unit => $rows)
            <section class="overflow-x-auto rounded-2xl border border-line bg-white">
                <div class="border-b border-line bg-surface px-3 py-2 text-xs font-bold">{{ $unit }}</div>
                <table class="b-table min-w-[760px]">
                    <tbody>
                        @foreach ($rows as $j)
                            @php $h = $j->pegawai->where('aktif', true); @endphp
                            <tr wire:key="j-{{ $j->id }}" @class(['opacity-50' => ! $j->aktif])>
                                <td class="w-[34%]"><div class="font-bold">{{ $j->nama }}</div><div class="text-xs text-muted">{{ $j->jenjang->label() }}{{ $j->eselon ? ' · '.$j->eselon : '' }}{{ $j->kode ? ' · '.$j->kode : '' }}</div></td>
                                <td class="text-xs">Atasan: {{ $j->atasan?->nama ?? '—' }}</td>
                                <td class="text-xs">
                                    @if ($j->isPejabat()) {{ $h->first()?->name ?? 'Kosong' }} @else {{ $h->count() }} pegawai @endif
                                    @if ($j->plhAktif())<br><x-brief.status tone="gold">Plh: {{ $j->plh?->name }}</x-brief.status>@endif
                                </td>
                                <td class="text-xs">@if ($j->aktif && $j->jenjang->value !== 'kadis')<a href="{{ route('admin.tupoksi', ['jabatan' => $j->id]) }}" wire:navigate class="font-bold text-navy-700 underline">Tupoksi: {{ $j->tupoksi_count ?: 'belum ada' }}</a>@endif</td>
                                <td class="text-right"><button wire:click="ubah({{ $j->id }})" class="text-xs font-bold text-green-600">Ubah</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach
    </x-brief.page>

    <x-brief.sheet show="sheet" :judul="$editId ? 'Ubah jabatan' : 'Tambah jabatan'" lebar="lg:max-w-2xl">
        <form wire:submit="simpan" class="grid gap-3 lg:grid-cols-2">
            <div class="lg:col-span-2"><label class="b-label">Nama jabatan</label><input wire:model="form.nama" class="b-input">@error('form.nama')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">Jenjang dalam rantai arahan</label><select wire:model="form.jenjang" class="b-input">@foreach (\App\Enums\Jenjang::options() as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
            <div><label class="b-label">Eselon (opsional)</label><input wire:model="form.eselon" class="b-input" placeholder="III.b"></div>
            <div><label class="b-label">Unit</label><select wire:model="form.unit_id" class="b-input"><option value="">—</option>@foreach (\App\Models\Unit::orderBy('urutan')->get() as $u)<option value="{{ $u->id }}">{{ $u->nama }}</option>@endforeach</select>@error('form.unit_id')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">Atasan langsung</label><select wire:model="form.atasan_id" class="b-input"><option value="">—</option>@foreach ($this->opsiAtasan as $o)<option value="{{ $o->id }}">{{ $o->nama }}</option>@endforeach</select>@error('form.atasan_id')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">Nama tim (Ketua Tim / JF)</label><input wire:model="form.nama_tim" class="b-input"></div>
            <div class="grid grid-cols-2 gap-2"><div><label class="b-label">Kode khusus</label><input wire:model="form.kode" class="b-input" placeholder="SEKRETARIS"></div><div><label class="b-label">Urutan</label><input wire:model="form.urutan" type="number" class="b-input"></div></div>
            <label class="flex items-center gap-2 text-sm font-semibold lg:col-span-2"><input type="checkbox" wire:model="form.aktif" class="size-5 accent-green-600"> Aktif</label>
            @error('form.aktif')<p class="text-xs text-red-700 lg:col-span-2">{{ $message }}</p>@enderror

            <div class="rounded-xl border border-gold-200 bg-gold-50/60 p-3 lg:col-span-2">
                <div class="mb-2 text-xs font-bold text-gold-800">Pelaksana Harian (Plh) — saat pejabat definitif berhalangan</div>
                <div class="grid gap-2 lg:grid-cols-3">
                    <select wire:model="form.plh_user_id" class="b-input lg:col-span-3"><option value="">— Tidak ada —</option>@foreach (\App\Models\User::where('aktif', true)->whereNotNull('jabatan_id')->orderBy('name')->get(['id', 'name']) as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach</select>
                    <div><label class="b-label">Mulai</label><input type="date" wire:model="form.plh_mulai" class="b-input">@error('form.plh_mulai')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
                    <div><label class="b-label">Sampai</label><input type="date" wire:model="form.plh_sampai" class="b-input">@error('form.plh_sampai')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
                </div>
                <p class="mt-1 text-[11px] text-gold-800">Plh dapat menjalankan jabatan ini (pilih di menu samping) dan melihat seluruh data jabatan selama masa tugas.</p>
            </div>
            <div class="grid grid-cols-2 gap-2 lg:col-span-2"><button type="button" @click="open = false" class="b-btn-outline">Batal</button><button type="submit" class="b-btn-primary">Simpan</button></div>
        </form>
        @if ($editId)
            @php $rw = \App\Models\RiwayatJabatan::where('jabatan_id', $editId)->with('user')->orderByDesc('mulai')->limit(15)->get(); @endphp
            @if ($rw->count())
                <div class="mt-4 border-t border-line pt-3"><h3 class="mb-1 text-xs font-bold">Riwayat pemegang jabatan</h3>
                    @foreach ($rw as $r)<div class="text-xs text-muted">{{ $r->user->name }} · {{ $r->mulai->format('d/m/Y') }} – {{ $r->selesai?->format('d/m/Y') ?? 'sekarang' }}</div>@endforeach</div>
            @endif
        @endif
    </x-brief.sheet>
</div>
