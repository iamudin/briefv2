<?php

use App\Models\AuditLog;
use App\Models\Notifikasi;
use App\Models\SetupJabatan;
use App\Models\User;
use App\Support\Akses;
use Flux\Flux;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Setup Jabatan')] class extends Component {
    public int $langkah = 1;
    public string $dasar = '';
    public array $bawahanIds = [];
    public array $tim = [];
    public string $fungsi = '';
    public array $butir = [];
    public array $rhk = [];
    public ?int $plh = null;
    public bool $autoTerbit = true;

    public function mount(): void
    {
        $this->muat();
    }

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan()->load('unit', 'atasan.setupAktif.rhks', 'bawahan');
    }

    #[Computed]
    public function setup(): ?SetupJabatan
    {
        return SetupJabatan::where('jabatan_id', $this->jabatan->id)->orderByDesc('versi')->with('butir.pic', 'rhks', 'plh', 'penyetujuUser', 'pengisi')->first();
    }

    public function bisaUbah(): bool
    {
        return ! $this->setup || in_array($this->setup->status, ['draf', 'ditolak']);
    }

    protected function muat(): void
    {
        $s = $this->setup;
        $j = $this->jabatan;
        $this->langkah = $s && $this->bisaUbah() ? max(1, min(6, $s->langkah)) : 1;
        $this->dasar = $s->dasar_penetapan ?? '';
        $this->bawahanIds = array_map('intval', $s->bawahan_ids ?? $j->bawahan->pluck('id')->all());
        $this->tim = $s->tim_kerja ?? ($j->nama_tim ? [['nama' => $j->nama_tim, 'anggota' => $j->stafLangsung()->count()]] : []);
        $this->fungsi = $s->fungsi ?? '';
        $this->butir = $s ? $s->butir->map(fn ($b) => ['uraian' => $b->uraian, 'frekuensi' => $b->frekuensi, 'hari' => $b->hari, 'output' => $b->output, 'pic' => $b->pic_jabatan_id, 'tenggat' => $b->tenggat, 'rhk' => $b->kode_rhk])->all() : [];
        $this->rhk = $s ? $s->rhks->map(fn ($r) => ['atasan' => $r->rhk_atasan, 'saya' => $r->rhk_saya, 'indikator' => $r->indikator, 'target' => $r->target_bulanan])->all() : [];
        $this->plh = $s?->plh_user_id;
        $this->autoTerbit = $s->auto_terbit ?? true;
        if (! $this->butir) {
            $this->butir = [['uraian' => '', 'frekuensi' => 'harian', 'hari' => null, 'output' => '', 'pic' => '', 'tenggat' => '14.30', 'rhk' => '1']];
        }
        if (! $this->rhk) {
            $this->rhk = [['atasan' => '', 'saya' => '', 'indikator' => '', 'target' => '']];
        }
    }

    #[Computed]
    public function picOpsi()
    {
        return collect([$this->jabatan])->merge($this->jabatan->bawahan)->values();
    }

    #[Computed]
    public function plhOpsi()
    {
        $ids = $this->jabatan->bawahan->pluck('id');

        return User::whereIn('jabatan_id', $ids)->where('aktif', true)->orderBy('name')->get(['id', 'name', 'jabatan_id']);
    }

    public function tambah(string $list): void
    {
        $this->{$list}[] = match ($list) {
            'butir' => ['uraian' => '', 'frekuensi' => 'harian', 'hari' => null, 'output' => '', 'pic' => '', 'tenggat' => '14.30', 'rhk' => '1'],
            'rhk' => ['atasan' => '', 'saya' => '', 'indikator' => '', 'target' => ''],
            'tim' => ['nama' => '', 'anggota' => 0],
        };
    }

    public function hapus(string $list, int $i): void
    {
        unset($this->{$list}[$i]);
        $this->{$list} = array_values($this->{$list});
    }

    protected function aturan(int $l): array
    {
        return match ($l) {
            1 => ['dasar' => 'required|min:5|max:250'],
            2 => ['bawahanIds' => 'array', 'tim.*.nama' => 'required|max:120'],
            3 => ['fungsi' => 'required|min:10', 'butir' => 'array|min:3', 'butir.*.uraian' => 'required|max:250', 'butir.*.frekuensi' => 'required|in:harian,mingguan,bulanan,kondisional',
                'butir.*.pic' => 'required|integer', 'butir.*.output' => 'required|max:120', 'butir.*.tenggat' => ['required', 'regex:/^\d{2}[.:]\d{2}$/']],
            4 => ['rhk' => 'array|min:1', 'rhk.*.atasan' => 'required|max:250', 'rhk.*.saya' => 'required|max:250', 'rhk.*.indikator' => 'required|max:250', 'rhk.*.target' => 'required|max:40'],
            5 => ['plh' => 'nullable|exists:users,id', 'autoTerbit' => 'boolean'],
            default => [],
        };
    }

    protected function simpan(int $langkahBaru, ?string $status = null): void
    {
        DB::transaction(function () use ($langkahBaru, $status) {
            $s = $this->setup;
            if (! $s) {
                $s = SetupJabatan::create(['jabatan_id' => $this->jabatan->id, 'versi' => 1, 'status' => 'draf']);
            }
            $s->update([
                'langkah' => max($s->langkah, $langkahBaru),
                'status' => $status ?? ($s->status === 'ditolak' ? 'draf' : $s->status),
                'dasar_penetapan' => $this->dasar,
                'bawahan_ids' => array_values(array_map('intval', $this->bawahanIds)),
                'tim_kerja' => array_values($this->tim),
                'fungsi' => $this->fungsi,
                'plh_user_id' => $this->plh ?: null,
                'auto_terbit' => $this->autoTerbit,
                'diisi_oleh' => auth()->id(),
            ] + ($status === 'diajukan' ? ['diajukan_at' => now(), 'catatan_penyetuju' => null] : []));
            $s->butir()->delete();
            foreach (array_values($this->butir) as $i => $b) {
                if (blank($b['uraian'])) {
                    continue;
                }
                $s->butir()->create(['uraian' => $b['uraian'], 'frekuensi' => $b['frekuensi'], 'hari' => in_array($b['frekuensi'], ['mingguan', 'bulanan']) ? ((int) $b['hari'] ?: 1) : null,
                    'output' => $b['output'], 'pic_jabatan_id' => $b['pic'] ?: null, 'tenggat' => str_replace(':', '.', $b['tenggat'] ?: '14.30'), 'kode_rhk' => $b['rhk'] ?? null, 'urutan' => $i]);
            }
            $s->rhks()->delete();
            foreach (array_values($this->rhk) as $i => $r) {
                if (blank($r['saya'])) {
                    continue;
                }
                $s->rhks()->create(['kode' => (string) ($i + 1), 'rhk_atasan' => $r['atasan'], 'rhk_saya' => $r['saya'], 'indikator' => $r['indikator'], 'target_bulanan' => $r['target']]);
            }
        });
        unset($this->setup);
    }

    public function lanjut(): void
    {
        if ($aturan = $this->aturan($this->langkah)) {
            $this->validate($aturan, [], ['butir' => 'butir tugas rutin', 'dasar' => 'dasar penetapan', 'fungsi' => 'fungsi']);
        }
        if ($this->langkah < 6) {
            $this->simpan($this->langkah + 1);
            $this->langkah++;

            return;
        }
        foreach (range(1, 5) as $l) {
            if ($aturan = $this->aturan($l)) {
                $this->validate($aturan);
            }
        }
        $this->simpan(6, 'diajukan');
        $atasan = $this->jabatan->atasan;
        if ($atasan) {
            Notifikasi::kirim($atasan, null, 'Setup jabatan menunggu persetujuan', $this->jabatan->nama.' mengajukan setup versi '.$this->setup->versi, route('setup.tinjau', $this->setup), 'setup');
        }
        AuditLog::catat('setup_diajukan', $this->setup);
        Flux::toast(variant: 'success', text: 'Terkirim. Menunggu persetujuan '.($atasan?->nama ?? 'atasan').'.');
    }

    public function kembali(): void
    {
        $this->langkah = max(1, $this->langkah - 1);
    }

    public function ke(int $l): void
    {
        if ($this->setup && $l <= $this->setup->langkah) {
            $this->langkah = $l;
        }
    }

    public function simpanDraf(): void
    {
        $this->simpan($this->langkah);
        Flux::toast(text: 'Draf disimpan.');
    }

    /** Revisi: salin setup yang berlaku menjadi versi baru (draf). */
    public function revisi(): void
    {
        $lama = $this->setup;
        abort_unless($lama && $lama->status === 'disetujui', 403);
        DB::transaction(function () use ($lama) {
            $baru = $lama->replicate(['status', 'diajukan_at', 'disetujui_at', 'penyetuju_jabatan_id', 'penyetuju_user_id', 'catatan_penyetuju', 'diingatkan_at']);
            $baru->fill(['versi' => $lama->versi + 1, 'status' => 'draf', 'langkah' => 1, 'diisi_oleh' => auth()->id()])->save();
            foreach ($lama->butir as $b) {
                $baru->butir()->create($b->only(['uraian', 'frekuensi', 'hari', 'output', 'pic_jabatan_id', 'kode_rhk', 'tenggat', 'urutan']));
            }
            foreach ($lama->rhks as $r) {
                $baru->rhks()->create($r->only(['kode', 'rhk_atasan', 'rhk_saya', 'indikator', 'target_bulanan']));
            }
        });
        unset($this->setup);
        $this->muat();
        Flux::toast(text: 'Versi baru dibuat. Setup lama tetap berlaku sampai versi baru disetujui.');
    }
}; ?>

@php
    $j = $this->jabatan;
    $s = $this->setup;
    $ubah = $this->bisaUbah();
    $judul = \App\Models\SetupJabatan::LANGKAH;
    $jadwal = match ($j->jenjang->level()) {
        2 => [['Arahan ke Eselon IV dan Ketua Tim', '≤ '.\App\Support\Jam::teks('batas_eselon3')], ['Tanggapi instruksi prioritas Kadis', '≤ '.\App\Models\Pengaturan::int('menit.tanggap_prioritas').' menit'], ['Tinjau tugas macet', 'Rabu 14.00'], ['Rapat evaluasi mingguan', 'Jumat 10.00']],
        default => [['Bagi tugas ke staf / anggota tim', '≤ '.\App\Support\Jam::teks('batas_eselon4')], ['Verifikasi laporan anggota', \App\Support\Jam::teks('batas_laporan').'–'.\App\Support\Jam::teks('batas_verifikasi')], ['Dialog kinerja anggota', 'Bulanan']],
    };
@endphp
<div>
    <x-brief.hero kicker="Formulir setup awal · diisi sekali, berversi" :title="$ubah ? $judul[$langkah] : 'Setup Jabatan'"
        :badge="$ubah ? 'Langkah '.$langkah.' dari 6' : ($s->status === 'disetujui' ? 'Disetujui · versi '.$s->versi : 'Menunggu persetujuan')"
        :tone="$ubah ? 'gold' : ($s->status === 'disetujui' ? 'green' : 'gold')">
        @if ($ubah)
            <div class="flex gap-1.5">
                @foreach ($judul as $no => $t)
                    <button type="button" wire:click="ke({{ $no }})" title="{{ $t }}" @class(['h-1.5 flex-1 rounded-full', 'bg-gold-500' => $no <= $langkah, 'bg-navy-500' => $no > $langkah])></button>
                @endforeach
            </div>
        @endif
    </x-brief.hero>

    <x-brief.page class="lg:max-w-4xl">
        @if (! $ubah)
            @if ($s->status === 'diajukan')
                <section class="rounded-2xl border border-gold-200 bg-gold-50 p-4 text-sm text-gold-800">Setup versi {{ $s->versi }} diajukan {{ $s->diajukan_at?->translatedFormat('j M Y H.i') }} dan menunggu persetujuan <b>{{ $j->atasan?->nama }}</b>. Setelah disetujui, tugas rutin mulai terbit besok pagi.</section>
            @else
                <section class="rounded-2xl border border-green-200 bg-green-50 p-4 text-sm text-green-800">Disetujui {{ $s->penyetujuUser?->name ? 'oleh '.$s->penyetujuUser->name : '' }} pada {{ $s->disetujui_at?->translatedFormat('j M Y') }}. Tugas rutin terbit otomatis setiap pagi.</section>
            @endif
            @include('partials.setup-ringkas', ['s' => $s])
            @if ($s->status === 'disetujui')
                <button wire:click="revisi" wire:confirm="Buat versi baru dari setup ini? Setup lama tetap berlaku sampai versi baru disetujui." class="b-btn-outline">Ajukan perubahan (versi baru)</button>
            @endif
        @else
            @if ($s?->status === 'ditolak' || $s?->catatan_penyetuju)
                <section class="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-700"><b>Dikembalikan:</b> {{ $s->catatan_penyetuju }}</section>
            @endif

            @if ($langkah === 1)
                <section class="b-card grid gap-3 lg:grid-cols-2">
                    <div class="lg:col-span-2"><label class="b-label">Nama jabatan</label><input class="b-input bg-surface" value="{{ $j->nama }}" readonly></div>
                    <div><label class="b-label">Jenjang</label><input class="b-input bg-surface" value="{{ $j->jenjang->label() }}{{ $j->eselon ? ' · '.$j->eselon : '' }}" readonly></div>
                    <div><label class="b-label">Unit</label><input class="b-input bg-surface" value="{{ $j->unit->nama }}" readonly></div>
                    <div class="lg:col-span-2"><label class="b-label">Atasan langsung</label><input class="b-input bg-surface" value="{{ $j->atasan?->nama ?? '—' }}" readonly></div>
                    <div class="lg:col-span-2"><label class="b-label" for="dasar">Dasar penetapan jabatan</label>
                        <input id="dasar" wire:model="dasar" class="b-input" placeholder="Perbup SOTK No. … Tahun … · SK penempatan No. …">
                        @error('dasar')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror</div>
                    <p class="text-[11px] text-muted lg:col-span-2">Nama, jenjang, unit, dan atasan diambil dari Master Data. Hubungi Admin Sekretariat bila tidak sesuai.</p>
                </section>
                <section class="rounded-2xl border border-gold-200 bg-gold-50 p-3.5 text-[13px] leading-relaxed text-gold-800">
                    <b>Posisi dalam rantai arahan:</b>
                    @if ($j->jenjang->level() === 2) menerima arahan umum dan instruksi prioritas Kadis, lalu menurunkannya ke Eselon IV / Ketua Tim paling lambat {{ \App\Support\Jam::teks('batas_eselon3') }}.
                    @else menerima arahan dari {{ $j->atasan?->nama }} paling lambat {{ \App\Support\Jam::teks('batas_eselon3') }}, membagi tugas ke staf paling lambat {{ \App\Support\Jam::teks('batas_eselon4') }}, dan memverifikasi laporan pukul {{ \App\Support\Jam::teks('batas_laporan') }}–{{ \App\Support\Jam::teks('batas_verifikasi') }}. @endif
                </section>
            @elseif ($langkah === 2)
                <section class="b-card flex flex-col gap-2.5">
                    <div><h2 class="b-h2">Bawahan langsung</h2><span class="b-sub">Yang menerima tugas dari Anda. Diambil dari data kepegawaian; centang yang benar.</span></div>
                    @forelse ($j->bawahan as $b)
                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border border-line px-3 py-2.5 has-checked:border-green-200 has-checked:bg-green-50">
                            <input type="checkbox" wire:model="bawahanIds" value="{{ $b->id }}" class="size-5 accent-green-600">
                            <span class="flex flex-col"><span class="text-sm font-semibold">{{ $b->nama }}</span><span class="text-xs text-muted">{{ $b->jenjang->label() }} · {{ $b->pegawai->where('aktif', true)->count() }} orang</span></span>
                        </label>
                    @empty
                        <span class="text-xs text-muted">Belum ada bawahan di Master Data.</span>
                    @endforelse
                </section>
                <section class="b-card flex flex-col gap-2.5">
                    <h2 class="b-h2">Tim kerja</h2>
                    @foreach ($tim as $i => $t)
                        <div class="flex gap-2" wire:key="tim-{{ $i }}">
                            <input wire:model="tim.{{ $i }}.nama" class="b-input" placeholder="Nama tim">
                            <input wire:model="tim.{{ $i }}.anggota" type="number" min="0" class="b-input w-24" aria-label="Jumlah anggota">
                            <button type="button" wire:click="hapus('tim', {{ $i }})" class="px-2 text-xs font-bold text-red-700">Hapus</button>
                        </div>
                    @endforeach
                    <button type="button" wire:click="tambah('tim')" class="min-h-10 rounded-xl border border-dashed border-line-strong text-[13px] font-bold text-navy-900">+ Tambah tim kerja</button>
                </section>
            @elseif ($langkah === 3)
                <section class="b-card flex flex-col gap-2">
                    <label class="b-h2" for="fungsi">Fungsi unit atau jabatan</label>
                    <textarea id="fungsi" wire:model="fungsi" rows="3" class="b-input"></textarea>
                    @error('fungsi')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    <span class="text-[11px] text-muted">Salin dari Perbup SOTK dan Anjab/ABK.</span>
                </section>
                <section class="b-card flex flex-col gap-2.5">
                    <div><h2 class="b-h2">Butir tugas rutin <span class="font-normal text-muted">(min. 3)</span></h2><span class="b-sub">Terbit otomatis sesuai frekuensi dan langsung masuk ke PIC.</span></div>
                    @error('butir')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    @foreach ($butir as $i => $b)
                        <div class="grid gap-2 rounded-xl border border-line bg-surface/60 p-3 lg:grid-cols-6" wire:key="bt-{{ $i }}">
                            <input wire:model="butir.{{ $i }}.uraian" class="b-input lg:col-span-6" placeholder="Uraian tugas">
                            <select wire:model.live="butir.{{ $i }}.frekuensi" class="b-input lg:col-span-2" aria-label="Frekuensi">
                                @foreach (\App\Models\ButirTugasRutin::FREKUENSI as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                            </select>
                            @if (in_array($b['frekuensi'], ['mingguan', 'bulanan']))
                                <select wire:model="butir.{{ $i }}.hari" class="b-input" aria-label="Hari/tanggal">
                                    @if ($b['frekuensi'] === 'mingguan')
                                        @foreach ([1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat'] as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
                                    @else
                                        @foreach (range(1, 28) as $d)<option value="{{ $d }}">Tgl {{ $d }}</option>@endforeach
                                    @endif
                                </select>
                            @endif
                            <input wire:model="butir.{{ $i }}.tenggat" class="b-input" placeholder="Tenggat 14.30">
                            <input wire:model="butir.{{ $i }}.output" class="b-input lg:col-span-2" placeholder="Output">
                            <select wire:model="butir.{{ $i }}.pic" class="b-input lg:col-span-4" aria-label="PIC">
                                <option value="">PIC…</option>
                                @foreach ($this->picOpsi as $o)<option value="{{ $o->id }}">{{ $o->id === $j->id ? 'Saya sendiri' : $o->nama }}</option>@endforeach
                            </select>
                            <div class="flex items-center gap-2 lg:col-span-2">
                                <input wire:model="butir.{{ $i }}.rhk" class="b-input" placeholder="Kode RHK">
                                <button type="button" wire:click="hapus('butir', {{ $i }})" class="px-2 text-xs font-bold text-red-700">Hapus</button>
                            </div>
                            @if ($errors->has("butir.$i.*"))<p class="text-xs text-red-700 lg:col-span-6">Lengkapi uraian, output, PIC, dan tenggat.</p>@endif
                        </div>
                    @endforeach
                    <button type="button" wire:click="tambah('butir')" class="min-h-10 rounded-xl border border-dashed border-line-strong text-[13px] font-bold text-navy-900">+ Tambah butir tugas</button>
                </section>
            @elseif ($langkah === 4)
                <section class="b-card flex flex-col gap-2.5">
                    <div><h2 class="b-h2">Kaskade kinerja</h2><span class="b-sub">RHK atasan yang Anda dukung, diturunkan menjadi RHK dan target Anda.</span></div>
                    <datalist id="rhk-atasan">@foreach ($j->atasan?->setupAktif?->rhks ?? [] as $r)<option value="{{ $r->rhk_saya }}">@endforeach</datalist>
                    @foreach ($rhk as $i => $r)
                        <div class="grid gap-2 rounded-xl border border-line bg-surface/60 p-3 lg:grid-cols-2" wire:key="rhk-{{ $i }}">
                            <div class="lg:col-span-2"><label class="b-label">RHK atasan</label><input wire:model="rhk.{{ $i }}.atasan" list="rhk-atasan" class="b-input"></div>
                            <div class="lg:col-span-2"><label class="b-label">RHK saya</label><input wire:model="rhk.{{ $i }}.saya" class="b-input"></div>
                            <div><label class="b-label">Indikator</label><input wire:model="rhk.{{ $i }}.indikator" class="b-input"></div>
                            <div><label class="b-label">Target bulanan</label><div class="flex gap-2"><input wire:model="rhk.{{ $i }}.target" class="b-input" placeholder="≥ 90%"><button type="button" wire:click="hapus('rhk', {{ $i }})" class="px-2 text-xs font-bold text-red-700">Hapus</button></div></div>
                            @if ($errors->has("rhk.$i.*"))<p class="text-xs text-red-700 lg:col-span-2">Lengkapi seluruh kolom RHK.</p>@endif
                        </div>
                    @endforeach
                    <button type="button" wire:click="tambah('rhk')" class="min-h-10 rounded-xl border border-dashed border-line-strong text-[13px] font-bold text-navy-900">+ Tambah RHK</button>
                    <span class="text-[11px] text-muted">Mengacu Perjanjian Kinerja dan SKP tahun berjalan.</span>
                </section>
            @elseif ($langkah === 5)
                <section class="b-card flex flex-col gap-2">
                    <h2 class="b-h2">Jadwal yang berlaku untuk Anda</h2>
                    @foreach ($jadwal as [$apa, $jam])
                        <div class="flex justify-between border-b border-line py-2 text-[13px] last:border-0"><span>{{ $apa }}</span><b>{{ $jam }}</b></div>
                    @endforeach
                    <span class="text-[11px] text-muted">Jam ditetapkan Kepala Dinas dan tidak dapat diubah per pejabat.</span>
                </section>
                <section class="b-card flex flex-col gap-3">
                    <div>
                        <label class="b-label" for="plh">Pengganti bila berhalangan (Plh/Plt)</label>
                        <select id="plh" wire:model="plh" class="b-input">
                            <option value="">— Pilih —</option>
                            @foreach ($this->plhOpsi as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                        </select>
                        <p class="mt-1 text-[11px] text-muted">Menerima arahan bila Anda berhalangan. Penugasan Plh diaktifkan Admin Sekretariat sesuai surat tugas.</p>
                    </div>
                    <label class="flex items-center justify-between gap-3 rounded-xl border border-line px-3 py-3 text-sm font-semibold">
                        Terbitkan tugas rutin otomatis setiap pagi
                        <input type="checkbox" wire:model="autoTerbit" class="size-5 accent-green-600">
                    </label>
                </section>
            @else
                @include('partials.setup-ringkas', ['s' => $s])
            @endif

            <div class="sticky bottom-16 z-10 -mx-4 grid grid-cols-[1fr_2fr] gap-2 border-t border-line bg-white px-4 py-3 lg:static lg:mx-0 lg:flex lg:justify-end lg:rounded-2xl lg:border">
                <button type="button" wire:click="kembali" class="b-btn-outline" @disabled($langkah === 1)>Kembali</button>
                <button type="button" wire:click="simpanDraf" class="b-btn-ghost hidden lg:inline-flex">Simpan draf</button>
                <button type="button" wire:click="lanjut" @class(['lg:min-w-48', 'b-btn-primary' => $langkah === 6, 'b-btn-navy' => $langkah < 6])>{{ $langkah === 6 ? 'Kirim untuk disetujui' : 'Lanjut' }}</button>
            </div>
        @endif

        @if ($j->setups()->count() > 1)
            <section class="b-card flex flex-col gap-1.5">
                <h2 class="b-h2">Riwayat versi setup jabatan</h2>
                @foreach ($j->setups()->with('pengisi', 'penyetujuUser')->get() as $v)
                    <div class="flex justify-between text-xs"><span>Versi {{ $v->versi }} · diisi {{ $v->pengisi?->name ?? '—' }}</span><span class="font-semibold">{{ $v->statusLabel() }}</span></div>
                @endforeach
            </section>
        @endif
    </x-brief.page>
</div>
