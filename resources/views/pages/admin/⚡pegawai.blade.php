<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Jabatan;
use App\Models\RiwayatJabatan;
use App\Models\Unit;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Master Pegawai')] class extends Component {
    use WithPagination;

    #[Url]
    public string $cari = '';
    #[Url]
    public string $unit = '';
    #[Url]
    public string $status = 'aktif';
    #[Url]
    public string $jabatan = ''; // '' semua · 'tanpa' tanpa jabatan · id jabatan
    #[Url]
    public string $peran = ''; // '' semua · nilai Role · 'earsip' ber-akses E-Arsip
    #[Url]
    public string $kepegawaian = ''; // '' semua · PNS · PPPK · Non-ASN

    public const KEPEGAWAIAN = ['PNS', 'PPPK', 'Non-ASN'];

    public bool $sheet = false;
    public ?int $editId = null;
    public array $form = [];

    public function updating($name): void
    {
        if (in_array($name, ['cari', 'unit', 'status', 'jabatan', 'peran', 'kepegawaian'])) {
            $this->resetPage();
        }
    }

    /** Ganti unit: lepas filter jabatan yang tidak berada di unit tersebut. */
    public function updatedUnit(): void
    {
        if ($this->jabatan !== '' && $this->jabatan !== 'tanpa' && ! $this->opsiJabatan->contains('id', (int) $this->jabatan)) {
            $this->jabatan = '';
        }
    }

    public function resetFilter(): void
    {
        $this->reset('cari', 'unit', 'jabatan', 'peran', 'kepegawaian');
        $this->status = 'aktif';
        $this->resetPage();
    }

    public function adaFilter(): bool
    {
        return $this->cari !== '' || $this->unit !== '' || $this->jabatan !== '' || $this->peran !== '' || $this->kepegawaian !== '' || $this->status !== 'aktif';
    }

    /** Pilihan filter jabatan (dipersempit oleh filter unit). */
    #[Computed]
    public function opsiJabatan()
    {
        $unitIds = $this->unit ? (Unit::find($this->unit)?->descendantIds() ?? []) : null;

        return $this->jabatans->when($unitIds !== null, fn ($c) => $c->whereIn('unit_id', $unitIds))->values();
    }

    #[Computed]
    public function units()
    {
        return Unit::orderBy('urutan')->get();
    }

    #[Computed]
    public function jabatans()
    {
        return Jabatan::where('aktif', true)->with('unit', 'pegawai')->orderBy('urutan')->get();
    }

    #[Computed]
    public function pegawai()
    {
        return $this->queryFilter()->with('jabatan.unit')->orderByRaw('jabatan_id is null')->orderBy('name')->paginate(25);
    }

    /** Query pegawai sesuai filter yang sedang dipakai. */
    protected function queryFilter()
    {
        return User::query()
            ->when($this->status === 'aktif', fn ($q) => $q->where('aktif', true))
            ->when($this->status === 'nonaktif', fn ($q) => $q->where('aktif', false))
            ->when($this->cari, fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$this->cari}%")->orWhere('nip', 'like', "%{$this->cari}%")->orWhere('email', 'like', "%{$this->cari}%")))
            ->when($this->unit, fn ($q) => $q->whereHas('jabatan', fn ($j) => $j->whereIn('unit_id', Unit::find($this->unit)?->descendantIds() ?? [])))
            ->when($this->jabatan === 'tanpa', fn ($q) => $q->whereNull('jabatan_id'))
            ->when($this->jabatan !== '' && $this->jabatan !== 'tanpa', fn ($q) => $q->where('jabatan_id', (int) $this->jabatan))
            ->when($this->peran === 'earsip', fn ($q) => $q->where(fn ($w) => $w->where('akses_earsip', true)->orWhere('role', Role::OperatorSurat->value)))
            ->when(Role::tryFrom($this->peran), fn ($q, $r) => $q->where('role', $r->value))
            ->when(in_array($this->kepegawaian, self::KEPEGAWAIAN, true), fn ($q) => $q->where('status_kepegawaian', $this->kepegawaian));
    }

    // ------------------------------------------------------------ reset kata sandi massal

    public bool $sheetReset = false;
    public string $cakupanReset = 'semua'; // semua (akun aktif) | filter (sesuai filter saat ini)
    public string $sandiBaru = '';
    public string $sandiBaru_confirmation = '';
    public string $sandiSaya = '';

    /**
     * Akun yang kena reset: semua akun aktif, atau sesuai filter. Akun sendiri tidak ikut; Admin Sekretariat
     * hanya dapat mereset akun berperan Pegawai / Operator Surat (sama seperti hak ubah pegawai).
     */
    protected function queryReset()
    {
        return ($this->cakupanReset === 'filter' ? $this->queryFilter() : User::where('aktif', true))
            ->whereKeyNot(auth()->id())
            ->when(! auth()->user()->isSuperAdmin(), fn ($q) => $q->whereIn('role', Role::untukAdmin()));
    }

    #[Computed]
    public function jumlahReset(): int
    {
        return $this->queryReset()->count();
    }

    public function bukaReset(): void
    {
        $this->reset('cakupanReset', 'sandiBaru', 'sandiBaru_confirmation', 'sandiSaya');
        $this->resetErrorBag();
        $this->sheetReset = true;
    }

    public function resetSandiMassal(): void
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        $this->validate([
            'cakupanReset' => ['required', Rule::in(['semua', 'filter'])],
            'sandiBaru' => ['required', 'string', 'min:8', 'max:100', 'confirmed'],
            'sandiSaya' => ['required', 'string', 'current_password'],
        ], ['sandiSaya.current_password' => 'Kata sandi Anda salah.'], ['sandiBaru' => 'kata sandi standar', 'sandiSaya' => 'kata sandi Anda']);

        $ids = $this->queryReset()->pluck('id');
        if ($ids->isEmpty()) {
            $this->addError('cakupanReset', 'Tidak ada akun yang dapat direset.');

            return;
        }
        DB::transaction(function () use ($ids) {
            $hash = Hash::make($this->sandiBaru);
            foreach ($ids->chunk(500) as $chunk) {
                // Token "ingat saya" & sesi yang sedang berjalan dicabut agar semua masuk ulang dengan kata sandi baru
                User::whereKey($chunk)->update(['password' => $hash, 'remember_token' => null]);
                DB::table(config('session.table', 'sessions'))->whereIn('user_id', $chunk)->delete();
            }
            AuditLog::catat('reset_sandi_massal', null, ['jumlah' => $ids->count(), 'cakupan' => $this->cakupanReset]);
        });

        $this->reset('sheetReset', 'sandiBaru', 'sandiBaru_confirmation', 'sandiSaya');
        Flux::toast(variant: 'success', text: 'Kata sandi '.$ids->count().' akun diganti ke kata sandi standar. Sampaikan kepada pegawai dan minta mereka segera menggantinya.');
    }

    public function baru(): void
    {
        $this->editId = null;
        $this->form = ['name' => '', 'nip' => '', 'email' => '', 'no_wa' => '', 'status_kepegawaian' => 'PNS', 'role' => 'pegawai', 'jabatan_id' => '', 'aktif' => true, 'akses_earsip' => false, 'password' => '', 'dasar' => '', 'mulai' => today()->toDateString()];
        $this->resetValidation();
        $this->sheet = true;
    }

    public function ubah(int $id): void
    {
        $u = User::findOrFail($id);
        $this->editId = $id;
        $this->form = ['name' => $u->name, 'nip' => $u->nip, 'email' => $u->email, 'no_wa' => $u->no_wa, 'status_kepegawaian' => $u->status_kepegawaian,
            'role' => $u->role->value, 'jabatan_id' => $u->jabatan_id, 'aktif' => $u->aktif, 'akses_earsip' => $u->akses_earsip, 'password' => '', 'dasar' => '', 'mulai' => today()->toDateString()];
        $this->resetValidation();
        $this->sheet = true;
    }

    public function simpan(): void
    {
        $super = auth()->user()->isSuperAdmin();
        $data = $this->validate([
            'form.name' => 'required|max:120',
            'form.nip' => ['nullable', 'digits:18', Rule::unique('users', 'nip')->ignore($this->editId)],
            'form.email' => ['required', 'email', Rule::unique('users', 'email')->ignore($this->editId)],
            'form.no_wa' => ['nullable', 'regex:/^(08|628)\d{7,12}$/'],
            'form.status_kepegawaian' => 'required|in:PNS,PPPK,Non-ASN',
            'form.role' => ['required', Rule::in($super ? array_column(Role::cases(), 'value') : Role::untukAdmin())],
            'form.jabatan_id' => 'nullable|exists:jabatans,id',
            'form.aktif' => 'boolean',
            'form.akses_earsip' => 'boolean',
            'form.password' => [$this->editId ? 'nullable' : 'required', 'min:8'],
            'form.dasar' => 'nullable|max:150',
            'form.mulai' => 'required|date',
        ], [], ['form.name' => 'nama', 'form.nip' => 'NIP', 'form.no_wa' => 'nomor WA', 'form.password' => 'kata sandi'])['form'];

        // Admin Sekretariat tidak boleh mengubah peran akun yang sudah admin/super admin
        if (! $super && $this->editId && ! in_array(User::find($this->editId)->role->value, Role::untukAdmin(), true)) {
            $data['role'] = User::find($this->editId)->role->value;
        }

        // Operator surat harus staf berjabatan yang punya atasan langsung (pemaraf surat)
        if ($data['role'] === Role::OperatorSurat->value) {
            $jab = $data['jabatan_id'] ? Jabatan::find($data['jabatan_id']) : null;
            if (! $jab || $jab->isPejabat() || ! $jab->atasan_id || ! $data['aktif']) {
                $this->addError('form.role', 'Operator surat harus staf aktif dengan jabatan yang memiliki atasan langsung (pemaraf surat).');

                return;
            }
        }

        DB::transaction(function () use ($data) {
            $u = $this->editId ? User::findOrFail($this->editId) : new User;
            $jabLama = $u->jabatan_id;
            $jabBaru = $data['jabatan_id'] ?: null;
            if (! $data['aktif']) {
                $jabBaru = null;
            }
            $u->fill(collect($data)->only(['name', 'nip', 'email', 'no_wa', 'status_kepegawaian', 'role', 'aktif', 'akses_earsip'])->all());
            $u->nip = $data['nip'] ?: null;
            if ($data['password']) {
                $u->password = Hash::make($data['password']);
            }
            $u->email_verified_at ??= now();
            $u->save();
            if ((int) $jabLama !== (int) $jabBaru) {
                app(\App\Services\PegawaiService::class)->tetapkanJabatan($u, $jabBaru, $data['mulai'], $data['dasar'] ?: null, auth()->id());
            }
            AuditLog::catat($this->editId ? 'ubah_pegawai' : 'tambah_pegawai', $u, ['jabatan' => [$jabLama, $jabBaru]]);
        });

        $this->sheet = false;
        unset($this->pegawai, $this->jabatans);
        Flux::toast(variant: 'success', text: 'Data pegawai disimpan.');
    }
}; ?>

@php $jabSel = collect($form['jabatan_id'] ?? null ? [$this->jabatans->firstWhere('id', $form['jabatan_id'])] : [])->filter()->first(); @endphp
<div>
    <x-brief.hero kicker="Master data · Admin Sekretariat" title="Pegawai">
        <x-slot:aksi>
            <div class="flex shrink-0 gap-2">
                <button wire:click="bukaReset" class="b-btn min-h-10 border border-navy-500 px-3 text-white hover:bg-navy-700" data-test="buka-reset-sandi"><flux:icon name="key" class="size-4" /><span class="hidden sm:inline">Reset kata sandi</span></button>
                <button wire:click="baru" class="b-btn-gold min-h-10">+ Tambah</button>
            </div>
        </x-slot:aksi>
    </x-brief.hero>
    <x-brief.page>
        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
            <input wire:model.live.debounce.300ms="cari" class="b-input sm:col-span-2" placeholder="Cari nama, NIP, atau email" aria-label="Cari">
            <select wire:model.live="unit" class="b-input" aria-label="Filter unit"><option value="">Semua unit</option>@foreach ($this->units as $u)<option value="{{ $u->id }}">{{ str_repeat('— ', $u->parent_id ? ($u->parent?->parent_id ? 2 : 1) : 0) }}{{ $u->nama }}</option>@endforeach</select>
            <select wire:model.live="jabatan" class="b-input" aria-label="Filter jabatan">
                <option value="">Semua jabatan</option>
                <option value="tanpa">— Tanpa jabatan —</option>
                @foreach ($this->opsiJabatan->groupBy(fn ($j) => $j->unit->nama) as $unitNama => $list)
                    <optgroup label="{{ $unitNama }}">
                        @foreach ($list as $j)<option value="{{ $j->id }}">{{ $j->nama }}</option>@endforeach
                    </optgroup>
                @endforeach
            </select>
            <select wire:model.live="peran" class="b-input" aria-label="Filter peran">
                <option value="">Semua peran</option>
                @foreach (\App\Enums\Role::options() as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                <option value="earsip">Ber-akses E-Arsip</option>
            </select>
            <select wire:model.live="kepegawaian" class="b-input" aria-label="Filter status kepegawaian">
                <option value="">Semua status kepegawaian</option>
                @foreach ($this::KEPEGAWAIAN as $k)<option value="{{ $k }}">{{ $k }}</option>@endforeach
            </select>
            <select wire:model.live="status" class="b-input" aria-label="Filter status akun"><option value="aktif">Aktif</option><option value="nonaktif">Nonaktif</option><option value="semua">Aktif & nonaktif</option></select>
            <div class="flex items-center justify-between gap-2 sm:justify-end">
                <span class="text-xs font-semibold text-muted" wire:loading.class="opacity-50">{{ $this->pegawai->total() }} pegawai</span>
                @if ($this->adaFilter())<button type="button" wire:click="resetFilter" class="b-btn-ghost min-h-9 px-3 text-xs">Reset filter</button>@endif
            </div>
        </div>

        <section class="overflow-x-auto rounded-2xl border border-line bg-white">
            <table class="b-table min-w-[760px]">
                <thead><tr><th>Nama · NIP</th><th>Jabatan</th><th>Unit</th><th>Status</th><th>Peran</th><th></th></tr></thead>
                <tbody>
                    @foreach ($this->pegawai as $p)
                        <tr wire:key="p-{{ $p->id }}" @class(['opacity-60' => ! $p->aktif])>
                            <td><div class="font-bold">{{ $p->name }}</div><div class="text-xs text-muted">{{ $p->nip ?? '—' }} · {{ $p->email }}</div></td>
                            <td>{{ $p->jabatan?->nama ?? '—' }}@if ($p->jabatan?->isPejabat())<x-brief.status tone="navy" class="ms-1">pejabat</x-brief.status>@endif</td>
                            <td class="text-xs">{{ $p->jabatan?->unit?->nama ?? '—' }}</td>
                            <td class="text-xs">{{ $p->status_kepegawaian }}{{ $p->aktif ? '' : ' · nonaktif' }}</td>
                            <td class="text-xs">{{ $p->role->label() }}@if ($p->akses_earsip && ! $p->isOperatorSurat())<x-brief.status tone="navy" class="ms-1">E-Arsip</x-brief.status>@endif</td>
                            <td class="text-right"><button wire:click="ubah({{ $p->id }})" class="text-xs font-bold text-green-600">Ubah</button></td>
                        </tr>
                    @endforeach
                    @if ($this->pegawai->isEmpty())
                        <tr><td colspan="6" class="py-8 text-center text-sm text-muted">Tidak ada pegawai yang cocok dengan filter.</td></tr>
                    @endif
                </tbody>
            </table>
        </section>
        {{ $this->pegawai->links() }}
    </x-brief.page>

    <x-brief.sheet show="sheet" :judul="$editId ? 'Ubah pegawai' : 'Tambah pegawai'" lebar="lg:max-w-2xl">
        <form wire:submit="simpan" class="grid gap-3 lg:grid-cols-2">
            <div class="lg:col-span-2"><label class="b-label">Nama lengkap</label><input wire:model="form.name" class="b-input">@error('form.name')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">NIP (opsional, 18 digit)</label><input wire:model="form.nip" class="b-input" inputmode="numeric">@error('form.nip')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">Status kepegawaian</label><select wire:model="form.status_kepegawaian" class="b-input"><option>PNS</option><option>PPPK</option><option>Non-ASN</option></select></div>
            <div><label class="b-label">Email (untuk login)</label><input wire:model="form.email" type="email" class="b-input">@error('form.email')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label">No. WhatsApp dinas</label><input wire:model="form.no_wa" class="b-input" placeholder="08…">@error('form.no_wa')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div class="lg:col-span-2">
                <label class="b-label">Jabatan</label>
                <select wire:model.live="form.jabatan_id" class="b-input">
                    <option value="">— Tanpa jabatan —</option>
                    @foreach ($this->jabatans->groupBy(fn ($j) => $j->unit->nama) as $unitNama => $list)
                        <optgroup label="{{ $unitNama }}">
                            @foreach ($list as $j)
                                @php $h = $j->isPejabat() ? $j->pegawai->firstWhere('aktif', true) : null; @endphp
                                <option value="{{ $j->id }}">{{ $j->nama }}{{ $h && $h->id !== $editId ? ' (kini: '.$h->name.')' : '' }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @if ($jabSel && $jabSel->isPejabat() && ($h = $jabSel->pegawai->firstWhere('aktif', true)) && $h->id !== $editId)
                    <p class="mt-1 rounded-lg bg-gold-50 px-2.5 py-1.5 text-xs text-gold-800">Jabatan pejabat hanya satu pemegang. {{ $h->name }} akan dilepas dari jabatan ini. Tupoksi, arahan, verifikasi, dan riwayat teguran tetap melekat pada jabatan dan terlihat oleh pemegang baru.</p>
                @endif
            </div>
            <div><label class="b-label">TMT jabatan</label><input wire:model="form.mulai" type="date" class="b-input"></div>
            <div><label class="b-label">Dasar (No. SK, bila mutasi)</label><input wire:model="form.dasar" class="b-input"></div>
            @php $bolehPeran = auth()->user()->isSuperAdmin() || in_array($form['role'] ?? 'pegawai', \App\Enums\Role::untukAdmin(), true); @endphp
            <div><label class="b-label">Peran sistem</label>
                <select wire:model.live="form.role" class="b-input" @disabled(! $bolehPeran)>
                    @foreach (\App\Enums\Role::options() as $k => $v)
                        @if (auth()->user()->isSuperAdmin() || in_array($k, \App\Enums\Role::untukAdmin(), true) || ($form['role'] ?? '') === $k)<option value="{{ $k }}">{{ $v }}</option>@endif
                    @endforeach
                </select>
                @error('form.role')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                @unless (auth()->user()->isSuperAdmin())<p class="mt-1 text-[11px] text-muted">Admin Sekretariat dapat menetapkan Pegawai / Operator Surat; peran lain hanya oleh Super Admin.</p>@endunless
            </div>
            <div><label class="b-label">{{ $editId ? 'Kata sandi baru (opsional)' : 'Kata sandi awal' }}</label><input wire:model="form.password" type="password" class="b-input" autocomplete="new-password">@error('form.password')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <label class="flex items-center gap-2 text-sm font-semibold lg:col-span-2"><input type="checkbox" wire:model="form.aktif" class="size-5 accent-green-600"> Aktif (nonaktif = pensiun/pindah; dilepas dari jabatan)</label>
            @if (! $jabSel?->isPejabat())
                <div class="rounded-xl border border-line bg-surface px-3 py-2.5 lg:col-span-2">
                    @if (($form['role'] ?? '') === 'operator_surat')
                        <div class="flex items-center gap-2 text-sm font-semibold"><flux:icon name="archive-box" class="size-5 text-navy-900" /> Akses E-Arsip otomatis (Operator Surat)</div>
                        <p class="mt-0.5 text-[11px] text-muted">Menginput surat masuk; surat diparaf oleh atasan langsung {{ $jabSel?->atasan?->nama ? '('.$jabSel->atasan->nama.')' : '' }} lalu diteruskan ke Kepala Dinas.</p>
                    @else
                        <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" wire:model="form.akses_earsip" class="size-5 accent-green-600"> Akses E-Arsip (staf)</label>
                        <p class="mt-0.5 text-[11px] text-muted">Staf hanya dapat membuka menu E-Arsip dan menerima disposisi surat bila diberi akses. Pejabat selalu memiliki akses.</p>
                    @endif
                </div>
            @endif
            <div class="grid grid-cols-2 gap-2 lg:col-span-2">
                <button type="button" @click="open = false" class="b-btn-outline">Batal</button>
                <button type="submit" class="b-btn-primary">Simpan</button>
            </div>
        </form>
        @if ($editId)
            @php $rw = \App\Models\RiwayatJabatan::where('user_id', $editId)->with('jabatan')->orderByDesc('mulai')->get(); @endphp
            @if ($rw->count())
                <div class="mt-4 border-t border-line pt-3">
                    <h3 class="mb-1 text-xs font-bold">Riwayat jabatan</h3>
                    @foreach ($rw as $r)<div class="text-xs text-muted">{{ $r->jabatan->nama }} · {{ $r->mulai->format('d/m/Y') }} – {{ $r->selesai?->format('d/m/Y') ?? 'sekarang' }} {{ $r->dasar ? '· '.$r->dasar : '' }}</div>@endforeach
                </div>
            @endif
        @endif
    </x-brief.sheet>

    <x-brief.sheet show="sheetReset" judul="Reset kata sandi massal">
        <form wire:submit="resetSandiMassal" class="flex flex-col gap-3" data-test="form-reset-sandi">
            <p class="text-[13px] text-muted">Semua akun yang dipilih diberi <b class="text-ink">kata sandi standar yang Anda ketik</b>. Mereka keluar dari semua perangkat dan masuk ulang dengan kata sandi itu.</p>
            <fieldset class="flex flex-col gap-1.5">
                <legend class="b-label">Akun yang direset</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="cakupanReset" value="semua" class="size-4 accent-navy-700"> Semua akun aktif</label>
                <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="cakupanReset" value="filter" class="size-4 accent-navy-700"> Hanya yang sesuai filter saat ini</label>
                @error('cakupanReset')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            </fieldset>
            <div class="rounded-xl bg-gold-50 px-3 py-2 text-[13px] text-gold-800" data-test="jumlah-reset">
                <b>{{ $sheetReset ? $this->jumlahReset : 0 }} akun</b> akan direset. Akun Anda sendiri tidak ikut{{ auth()->user()->isSuperAdmin() ? '' : '; Admin Sekretariat hanya mereset akun berperan Pegawai / Operator Surat' }}.
            </div>
            <div><label class="b-label" for="sandiBaru">Kata sandi standar baru</label><input id="sandiBaru" wire:model="sandiBaru" type="password" class="b-input" autocomplete="new-password" placeholder="Minimal 8 karakter">@error('sandiBaru')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div><label class="b-label" for="sandiBaru_confirmation">Ulangi kata sandi standar</label><input id="sandiBaru_confirmation" wire:model="sandiBaru_confirmation" type="password" class="b-input" autocomplete="new-password"></div>
            <div><label class="b-label" for="sandiSaya">Kata sandi Anda (konfirmasi)</label><input id="sandiSaya" wire:model="sandiSaya" type="password" class="b-input" autocomplete="current-password">@error('sandiSaya')<p class="text-xs text-red-700">{{ $message }}</p>@enderror</div>
            <div class="grid grid-cols-2 gap-2">
                <button type="button" @click="open = false" class="b-btn-outline">Batal</button>
                <button type="submit" class="b-btn-danger" wire:loading.attr="disabled" wire:confirm="Ganti kata sandi {{ $sheetReset ? $this->jumlahReset : 0 }} akun ke kata sandi standar? Mereka akan keluar dari semua perangkat.">Reset kata sandi</button>
            </div>
        </form>
    </x-brief.sheet>
</div>
