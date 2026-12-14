<?php

use App\Enums\Jenjang;
use App\Models\AuditLog;
use App\Models\ButirTugasRutin;
use App\Models\Jabatan;
use App\Models\Unit;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tupoksi seluruh pegawai, dikelola admin. Butir melekat pada jabatan: berlaku untuk semua pemegang
 * jabatan itu (staf: setiap pegawainya; pejabat: siapa pun yang menjabat) dan langsung berlaku tanpa persetujuan.
 */
new #[Title('Tupoksi Pegawai')] class extends Component {
    public const FORM = ['uraian' => '', 'frekuensi' => 'harian', 'hari' => 1, 'output' => '', 'tenggat' => '14.30', 'kode_rhk' => ''];

    #[Url]
    public string $cari = '';
    #[Url]
    public string $unit = '';
    #[Url]
    public string $jenjang = '';
    #[Url]
    public string $tampil = ''; // '' semua · 'kosong' belum ada tupoksi aktif · 'nonaktif' ada butir nonaktif
    #[Url(as: 'jabatan')]
    public ?int $jabatanId = null;

    public bool $sheet = false;
    public ?int $editId = null;
    public array $form = self::FORM;
    public string $fungsi = '';

    public function mount(): void
    {
        if ($this->jabatanId) {
            $this->buka($this->jabatanId);
        }
    }

    /** Semua jabatan aktif selain Kepala Dinas (Kadis tidak menerima tugas rutin). */
    #[Computed]
    public function semua()
    {
        return Jabatan::where('aktif', true)->where('jenjang', '!=', Jenjang::Kadis->value)
            ->with(['unit', 'tupoksi', 'pegawai' => fn ($q) => $q->where('aktif', true)->orderBy('name')])
            ->orderBy('urutan')->get();
    }

    #[Computed]
    public function list()
    {
        $unitIds = $this->unit ? (Unit::find($this->unit)?->descendantIds() ?? []) : null;
        $cari = mb_strtolower(trim($this->cari));

        return $this->semua
            ->when($unitIds !== null, fn ($c) => $c->whereIn('unit_id', $unitIds))
            ->when($this->jenjang !== '', fn ($c) => $c->filter(fn ($j) => $j->jenjang->value === $this->jenjang))
            ->when($this->tampil === 'kosong', fn ($c) => $c->filter(fn ($j) => $j->tupoksi->where('status', 'aktif')->isEmpty()))
            ->when($this->tampil === 'nonaktif', fn ($c) => $c->filter(fn ($j) => $j->tupoksi->where('status', 'nonaktif')->isNotEmpty()))
            ->when($cari !== '', fn ($c) => $c->filter(fn ($j) => str_contains(mb_strtolower(collect([$j->nama, $j->nama_tim])
                ->merge($j->pegawai->pluck('name'))->merge($j->pegawai->pluck('nip'))->merge($j->tupoksi->pluck('uraian'))->implode('|')), $cari)))
            ->groupBy(fn ($j) => $j->unit->nama);
    }

    #[Computed]
    public function ringkas(): array
    {
        [$ada, $kosong] = $this->semua->partition(fn ($j) => $j->tupoksi->where('status', 'aktif')->isNotEmpty());
        $orang = fn ($c) => $c->sum(fn ($j) => $j->pegawai->count());

        return [
            'ada' => $ada->count(), 'kosong' => $kosong->count(), 'jabatan' => $ada->count() + $kosong->count(),
            'pegawaiAda' => $orang($ada), 'pegawai' => $orang($ada) + $orang($kosong),
            'nonaktif' => $this->semua->sum(fn ($j) => $j->tupoksi->where('status', 'nonaktif')->count()),
        ];
    }

    #[Computed]
    public function dipilih(): ?Jabatan
    {
        return $this->jabatanId ? $this->semua->firstWhere('id', $this->jabatanId) : null;
    }

    protected function segarkan(): void
    {
        unset($this->semua, $this->list, $this->ringkas, $this->dipilih);
    }

    public function buka(int $id): void
    {
        $this->jabatanId = $id;
        unset($this->dipilih);
        if (! $this->dipilih) {
            $this->jabatanId = null;

            return;
        }
        $this->fungsi = (string) $this->dipilih->fungsi;
        $this->batalUbah();
        $this->sheet = true;
    }

    public function updatedSheet(bool $buka): void
    {
        if (! $buka) {
            $this->jabatanId = null;
            $this->batalUbah();
        }
    }

    protected function jabatan(): Jabatan
    {
        return $this->dipilih ?? abort(404);
    }

    public function ubah(int $id): void
    {
        $b = $this->jabatan()->tupoksi()->findOrFail($id);
        $this->resetValidation();
        $this->editId = $id;
        $this->form = ['uraian' => $b->uraian, 'frekuensi' => $b->frekuensi, 'hari' => $b->hari ?: 1, 'output' => (string) $b->output,
            'tenggat' => $b->tenggat, 'kode_rhk' => (string) $b->kode_rhk];
    }

    public function batalUbah(): void
    {
        $this->resetValidation();
        $this->editId = null;
        $this->form = self::FORM;
    }

    public function simpan(): void
    {
        $j = $this->jabatan();
        $frek = $this->form['frekuensi'] ?? '';
        $d = $this->validate([
            'form.uraian' => ['required', 'string', 'min:5', 'max:250', Rule::unique('butir_tugas_rutins', 'uraian')
                ->where(fn ($q) => $q->where('pic_jabatan_id', $j->id)->where('status', '!=', 'arsip'))->ignore($this->editId)],
            'form.frekuensi' => ['required', Rule::in(array_keys(ButirTugasRutin::FREKUENSI))],
            'form.hari' => match ($frek) {
                'mingguan' => 'required|integer|between:1,5',
                'bulanan' => 'required|integer|between:1,28',
                default => 'nullable',
            },
            'form.output' => 'required|string|max:120',
            'form.tenggat' => ['required', 'regex:/^([01]\d|2[0-3])[.:][0-5]\d$/'],
            'form.kode_rhk' => 'nullable|string|max:20',
        ], [
            'form.uraian.unique' => 'Butir ini sudah ada pada jabatan tersebut.',
            'form.tenggat.regex' => 'Tulis jam seperti 14.30.',
        ], ['form.uraian' => 'uraian tugas', 'form.hari' => 'hari/tanggal', 'form.output' => 'output', 'form.tenggat' => 'tenggat', 'form.kode_rhk' => 'kode RHK'])['form'];

        $data = [
            'uraian' => trim($d['uraian']), 'frekuensi' => $d['frekuensi'],
            'hari' => in_array($d['frekuensi'], ['mingguan', 'bulanan'], true) ? (int) $d['hari'] : null,
            'output' => trim($d['output']), 'tenggat' => str_replace(':', '.', $d['tenggat']), 'kode_rhk' => $d['kode_rhk'] ?: null,
        ];
        if ($this->editId) {
            $b = $j->tupoksi()->findOrFail($this->editId);
            $b->update($data);
        } else {
            $b = ButirTugasRutin::create($data + ['pic_jabatan_id' => $j->id, 'urutan' => ((int) $j->tupoksi()->max('urutan')) + 1]);
        }
        AuditLog::catat($this->editId ? 'ubah_tupoksi' : 'tambah_tupoksi', $b, ['jabatan' => $j->nama, 'uraian' => $b->uraian]);
        $teks = $this->editId ? 'Butir tupoksi diperbarui.' : 'Butir tupoksi ditambahkan.';
        $this->batalUbah();
        $this->segarkan();
        Flux::toast(variant: 'success', text: $teks);
    }

    public function ubahStatus(int $id): void
    {
        $b = $this->jabatan()->tupoksi()->findOrFail($id);
        $b->update(['status' => $b->status === 'aktif' ? 'nonaktif' : 'aktif']);
        AuditLog::catat('status_tupoksi', $b, ['status' => $b->status, 'uraian' => $b->uraian]);
        $this->segarkan();
    }

    public function aktifkanSemua(): void
    {
        $j = $this->jabatan();
        $n = $j->tupoksi()->where('status', 'nonaktif')->update(['status' => 'aktif']);
        AuditLog::catat('aktifkan_tupoksi', $j, ['butir' => $n]);
        $this->segarkan();
        Flux::toast(variant: 'success', text: "$n butir diaktifkan.");
    }

    /** Diarsipkan, bukan dihapus dari basis data, agar riwayat tugas tetap menautnya. */
    public function hapus(int $id): void
    {
        $b = $this->jabatan()->tupoksi()->findOrFail($id);
        $b->update(['status' => 'arsip']);
        AuditLog::catat('hapus_tupoksi', $b, ['uraian' => $b->uraian]);
        if ($this->editId === $id) {
            $this->batalUbah();
        }
        $this->segarkan();
        Flux::toast(text: 'Butir tupoksi dihapus.');
    }

    public function simpanFungsi(): void
    {
        $j = $this->jabatan();
        abort_unless($j->isPejabat(), 403);
        $this->validate(['fungsi' => 'nullable|string|max:1000']);
        $j->update(['fungsi' => trim($this->fungsi) ?: null]);
        AuditLog::catat('ubah_fungsi_jabatan', $j);
        $this->segarkan();
        Flux::toast(variant: 'success', text: 'Fungsi unit disimpan.');
    }
}; ?>

@php
    $r = $this->ringkas;
    $jab = $this->dipilih;
    $hariKerja = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat'];
@endphp
<div>
    <x-brief.hero kicker="Master data · berlaku untuk semua pegawai" title="Tupoksi Pegawai" />
    <x-brief.page>
        <div class="grid grid-cols-3 gap-2 sm:gap-3">
            <div class="b-card !px-3 !py-3 sm:!px-4"><div class="text-xs text-muted">Jabatan bertupoksi</div><div class="text-xl font-extrabold">{{ $r['ada'] }} <span class="text-sm font-semibold text-muted">dari {{ $r['jabatan'] }}</span></div></div>
            <div class="b-card !px-3 !py-3 sm:!px-4"><div class="text-xs text-muted">Pegawai yang tercakup</div><div class="text-xl font-extrabold">{{ $r['pegawaiAda'] }} <span class="text-sm font-semibold text-muted">dari {{ $r['pegawai'] }}</span></div></div>
            <div class="b-card !px-3 !py-3 sm:!px-4"><div class="text-xs text-muted">Butir nonaktif</div><div class="text-xl font-extrabold">{{ $r['nonaktif'] }}</div></div>
        </div>
        <p class="text-xs text-muted">Tupoksi melekat pada <b>jabatan</b> dan berlaku untuk semua pegawai di jabatan itu. Butir aktif terbit otomatis sebagai tugas rutin pukul {{ \App\Support\Jam::teks('terbit_rutin') }}; butir kondisional dipilih sendiri oleh pegawai di Tupoksi Saya. Perubahan tidak mengubah tugas yang sudah terbit.</p>

        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <input wire:model.live.debounce.300ms="cari" class="b-input sm:col-span-2" placeholder="Cari pegawai, jabatan, atau uraian tugas" aria-label="Cari">
            <select wire:model.live="unit" class="b-input" aria-label="Filter unit"><option value="">Semua unit</option>@foreach (\App\Models\Unit::orderBy('urutan')->get(['id', 'nama']) as $u)<option value="{{ $u->id }}">{{ $u->nama }}</option>@endforeach</select>
            <select wire:model.live="jenjang" class="b-input" aria-label="Filter jenjang"><option value="">Semua jenjang</option>@foreach (\App\Enums\Jenjang::options() as $k => $v)@continue($k === 'kadis')<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
            <select wire:model.live="tampil" class="b-input" aria-label="Filter kelengkapan">
                <option value="">Semua jabatan</option>
                <option value="kosong">Belum ada tupoksi ({{ $r['kosong'] }})</option>
                <option value="nonaktif">Ada butir nonaktif</option>
            </select>
        </div>

        @forelse ($this->list as $unitNama => $rows)
            <section class="overflow-hidden rounded-2xl border border-line bg-white" wire:key="u-{{ md5($unitNama) }}">
                <div class="border-b border-line bg-surface px-3 py-2 text-xs font-bold">{{ $unitNama }}</div>
                @foreach ($rows as $j)
                    @php $aktif = $j->tupoksi->where('status', 'aktif')->count(); $non = $j->tupoksi->where('status', 'nonaktif')->count(); @endphp
                    <div wire:key="j-{{ $j->id }}" class="grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-1.5 border-b border-line px-3 py-2.5 last:border-0 lg:grid-cols-[2fr_2fr_11rem_3rem]">
                        <div class="min-w-0"><div class="text-sm font-bold">{{ $j->nama }}</div><div class="text-xs text-muted">{{ $j->jenjang->label() }}</div></div>
                        <div class="col-span-2 row-start-2 min-w-0 text-xs lg:col-span-1 lg:row-start-auto">
                            @if ($j->pegawai->isEmpty()) <span class="text-muted">Belum ada pegawai</span>
                            @else {{ $j->pegawai->take(3)->pluck('name')->implode(', ') }}{{ $j->pegawai->count() > 3 ? ' +'.($j->pegawai->count() - 3).' lainnya' : '' }} @endif
                        </div>
                        <div class="col-span-2 row-start-3 flex flex-wrap gap-1 lg:col-span-1 lg:row-start-auto">
                            @if ($aktif)<x-brief.status tone="green">{{ $aktif }} butir</x-brief.status>@else<x-brief.status tone="red">Belum ada</x-brief.status>@endif
                            @if ($non)<x-brief.status tone="gold">{{ $non }} nonaktif</x-brief.status>@endif
                        </div>
                        <button type="button" wire:click="buka({{ $j->id }})" class="col-start-2 row-start-1 p-1 text-right text-xs font-bold text-green-600 lg:col-start-auto lg:row-start-auto" aria-label="Atur tupoksi {{ $j->nama }}">Atur</button>
                    </div>
                @endforeach
            </section>
        @empty
            <x-brief.kosong icon="document-text" judul="Tidak ada jabatan yang cocok">Ubah kata pencarian atau filter.</x-brief.kosong>
        @endforelse
    </x-brief.page>

    <x-brief.sheet show="sheet" lebar="lg:max-w-3xl">
        @if ($jab)
            <div class="flex flex-col gap-4" wire:key="sheet-{{ $jab->id }}">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold">{{ $jab->nama }}</h2>
                        <p class="text-xs text-muted">{{ $jab->jenjang->label() }} · {{ $jab->unit->nama }} · {{ $jab->pegawai->count() }} pegawai{{ $jab->pegawai->isNotEmpty() ? ': '.$jab->pegawai->pluck('name')->implode(', ') : '' }}</p>
                    </div>
                    <button type="button" @click="open = false" class="shrink-0 rounded-lg p-1 text-muted hover:bg-surface" aria-label="Tutup"><flux:icon name="x-mark" class="size-5" /></button>
                </div>

                @if ($jab->tupoksi->where('status', 'nonaktif')->count() > 1)
                    <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-gold-200 bg-gold-50 px-3 py-2.5 text-xs text-gold-800">
                        <span>{{ $jab->tupoksi->where('status', 'nonaktif')->count() }} butir belum berlaku.</span>
                        <button type="button" wire:click="aktifkanSemua" class="font-bold underline">Aktifkan semua</button>
                    </div>
                @endif

                <div class="flex flex-col">
                    @forelse ($jab->tupoksi as $b)
                        <div wire:key="b-{{ $b->id }}" @class(['flex flex-col gap-1.5 border-b border-line py-2.5 last:border-0 sm:flex-row sm:items-center sm:gap-3', 'rounded-lg bg-navy-50 px-2' => $editId === $b->id])>
                            <div class="min-w-0 flex-1">
                                <div @class(['text-sm font-semibold leading-snug', 'text-muted' => $b->status !== 'aktif'])>{{ $b->uraian }}</div>
                                <div class="text-xs text-muted">{{ $b->frekuensiLabel() }} · tenggat {{ $b->tenggat }} · output: {{ $b->output ?: '—' }}{{ $b->kode_rhk ? ' · RHK '.$b->kode_rhk : '' }}</div>
                            </div>
                            <div class="flex shrink-0 items-center gap-3 text-xs font-bold">
                                @if ($b->status !== 'aktif')<x-brief.status tone="gold">Nonaktif</x-brief.status>@endif
                                <button type="button" wire:click="ubah({{ $b->id }})" class="text-green-600">Ubah</button>
                                <button type="button" wire:click="ubahStatus({{ $b->id }})" class="text-navy-700">{{ $b->status === 'aktif' ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                                <button type="button" wire:click="hapus({{ $b->id }})" wire:confirm="Hapus butir tupoksi ini? Tugas yang sudah terbit tidak ikut terhapus." class="text-red-700">Hapus</button>
                            </div>
                        </div>
                    @empty
                        <p class="rounded-xl border border-dashed border-line-strong px-3 py-4 text-center text-xs text-muted">Jabatan ini belum punya tupoksi. Tambahkan butir pertama di bawah.</p>
                    @endforelse
                </div>

                <form wire:submit="simpan" class="flex flex-col gap-2.5 rounded-xl border border-line bg-surface/60 p-3">
                    <h3 class="text-sm font-bold">{{ $editId ? 'Ubah butir' : 'Tambah butir' }}</h3>
                    <div>
                        <label class="b-label" for="uraian">Uraian tugas</label>
                        <input id="uraian" wire:model="form.uraian" class="b-input" placeholder="mis. Verifikasi berkas permohonan masuk">
                        @error('form.uraian')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div class="grid gap-2.5 sm:grid-cols-2">
                        <div>
                            <label class="b-label" for="frekuensi">Frekuensi</label>
                            <select id="frekuensi" wire:model.live="form.frekuensi" class="b-input">@foreach (\App\Models\ButirTugasRutin::FREKUENSI as $k => $v)<option value="{{ $k }}">{{ $v }}{{ $k === 'kondisional' ? ' (dipilih pegawai)' : '' }}</option>@endforeach</select>
                        </div>
                        @if (in_array($form['frekuensi'] ?? '', ['mingguan', 'bulanan'], true))
                            <div>
                                <label class="b-label" for="hari">{{ $form['frekuensi'] === 'mingguan' ? 'Setiap hari' : 'Setiap tanggal' }}</label>
                                <select id="hari" wire:model="form.hari" class="b-input" wire:key="hari-{{ $form['frekuensi'] }}">
                                    @foreach ($form['frekuensi'] === 'mingguan' ? $hariKerja : array_combine(range(1, 28), range(1, 28)) as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                                </select>
                                @error('form.hari')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                            </div>
                        @endif
                        <div>
                            <label class="b-label" for="output">Output</label>
                            <input id="output" wire:model="form.output" class="b-input" placeholder="mis. Berkas terverifikasi">
                            @error('form.output')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                        </div>
                        <div class="grid grid-cols-2 gap-2.5">
                            <div>
                                <label class="b-label" for="tenggat">Tenggat</label>
                                <input id="tenggat" wire:model="form.tenggat" class="b-input" placeholder="14.30">
                                @error('form.tenggat')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label class="b-label" for="rhk">Kode RHK</label>
                                <input id="rhk" wire:model="form.kode_rhk" class="b-input" placeholder="opsional">
                                @error('form.kode_rhk')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button type="submit" class="b-btn-primary">{{ $editId ? 'Simpan perubahan' : 'Tambah butir' }}</button>
                        @if ($editId)<button type="button" wire:click="batalUbah" class="b-btn-outline">Batal</button>@endif
                    </div>
                </form>

                @if ($jab->isPejabat())
                    <form wire:submit="simpanFungsi" class="flex flex-col gap-2 border-t border-line pt-3">
                        <label class="b-label !mb-0" for="fungsi">Fungsi unit</label>
                        <textarea id="fungsi" wire:model="fungsi" rows="2" class="b-input" placeholder="Salin dari Perbup SOTK / Anjab"></textarea>
                        @error('fungsi')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-[11px] text-muted">Tampil di Tupoksi Saya milik bawahan langsung jabatan ini.</span>
                            <button type="submit" class="b-btn-outline min-h-9 text-xs">Simpan fungsi</button>
                        </div>
                    </form>
                @endif
            </div>
        @endif
    </x-brief.sheet>
</div>
