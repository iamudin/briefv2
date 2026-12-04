<?php

use App\Models\BebasTugas;
use App\Services\BebasTugasService;
use App\Support\Akses;
use Flux\Flux;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bebas Tugas: semua bawahan Kepala Dinas mengajukan cuti / izin / sakit (keterangan + bukti)
 * ke atasan langsung. Pejabat memutus pengajuan bawahan langsungnya (melekat pada jabatan,
 * terlihat oleh pejabat pengganti / Plh). Setelah disetujui pegawai tidak menerima instruksi
 * harian dan tidak dinilai pada rentang tanggal tersebut.
 */
new #[Title('Bebas Tugas')] class extends Component {
    use WithFileUploads;

    public const MIMES = 'jpg,jpeg,png,webp,pdf,doc,docx';

    #[Url]
    public string $tab = '';

    public string $jenis = 'cuti';
    public string $mulai = '';
    public string $sampai = '';
    public string $keterangan = '';
    public $bukti = null;
    public array $catatan = [];

    public function mount(): void
    {
        $this->mulai = $this->sampai = today()->toDateString();
        if (! in_array($this->tab, ['ajukan', 'persetujuan'], true)) {
            $this->tab = $this->bolehPutus && ($this->menunggu->isNotEmpty() || ! $this->bolehAjukan) ? 'persetujuan' : 'ajukan';
        }
    }

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan();
    }

    #[Computed]
    public function bolehAjukan(): bool
    {
        return BebasTugasService::bolehAjukan(auth()->user());
    }

    /** Pejabat (jabatan aktif, termasuk Plh) memutus pengajuan bawahan langsung. */
    #[Computed]
    public function bolehPutus(): bool
    {
        return (bool) $this->jabatan?->isPejabat();
    }

    #[Computed]
    public function milikSaya()
    {
        return BebasTugas::where('user_id', auth()->id())->with('atasanJabatan', 'pemutus')->latest()->limit(20)->get();
    }

    #[Computed]
    public function menunggu()
    {
        return $this->bolehPutus ? BebasTugas::where('atasan_jabatan_id', $this->jabatan->id)->where('status', 'menunggu')
            ->with('user.jabatan')->oldest()->get() : collect();
    }

    /** Bawahan yang sedang / akan bebas tugas (disetujui, belum berakhir). */
    #[Computed]
    public function berjalan()
    {
        return $this->bolehPutus ? BebasTugas::where('atasan_jabatan_id', $this->jabatan->id)->disetujui()
            ->where('sampai', '>=', today()->toDateString())->with('user.jabatan')->orderBy('mulai')->get() : collect();
    }

    #[Computed]
    public function riwayatPutusan()
    {
        return $this->bolehPutus ? BebasTugas::where('atasan_jabatan_id', $this->jabatan->id)->whereIn('status', ['disetujui', 'ditolak'])
            ->where(fn ($q) => $q->where('status', 'ditolak')->orWhere('sampai', '<', today()->toDateString()))
            ->with('user', 'pemutus')->latest('diputus_at')->limit(10)->get() : collect();
    }

    public function ajukan(): void
    {
        abort_unless($this->bolehAjukan, 403);
        $this->validate([
            'jenis' => 'required|in:'.implode(',', array_keys(BebasTugas::JENIS)),
            'mulai' => 'required|date|after_or_equal:'.today()->subDays(14)->toDateString(),
            'sampai' => 'required|date|after_or_equal:mulai',
            'keterangan' => 'required|min:5|max:1000',
            'bukti' => 'required|file|max:5120|mimes:'.self::MIMES,
        ], [
            'mulai.after_or_equal' => 'Tanggal mulai paling lambat 14 hari ke belakang.',
            'sampai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'bukti.required' => 'Lampirkan bukti foto atau dokumen (mis. surat cuti, surat keterangan dokter).',
            'bukti.mimes' => 'Bukti harus foto (JPG/PNG/WEBP), PDF, atau Word.',
            'bukti.max' => 'Bukti maksimal 5 MB.',
        ], ['mulai' => 'tanggal mulai', 'sampai' => 'tanggal selesai']);
        if (Date::parse($this->mulai)->diffInDays(Date::parse($this->sampai)) > 90) {
            $this->addError('sampai', 'Rentang bebas tugas paling lama 90 hari.');

            return;
        }

        $bt = app(BebasTugasService::class)->ajukan(auth()->user(), ['jenis' => $this->jenis, 'mulai' => $this->mulai, 'sampai' => $this->sampai, 'keterangan' => $this->keterangan], $this->bukti);
        $this->reset('keterangan', 'bukti');
        $this->jenis = 'cuti';
        $this->mulai = $this->sampai = today()->toDateString();
        unset($this->milikSaya);
        Flux::toast(variant: 'success', text: 'Pengajuan '.mb_strtolower($bt->jenisLabel()).' dikirim ke '.($bt->atasanJabatan?->nama ?? 'atasan').'.');
    }

    public function batalkan(int $id): void
    {
        app(BebasTugasService::class)->batalkan(BebasTugas::findOrFail($id), auth()->user());
        unset($this->milikSaya);
        Flux::toast(text: 'Pengajuan dibatalkan.');
    }

    public function putuskan(int $id, bool $setuju): void
    {
        abort_unless($this->bolehPutus, 403);
        $this->resetErrorBag();
        $bt = BebasTugas::where('atasan_jabatan_id', $this->jabatan->id)->findOrFail($id);
        if (! $setuju) {
            $this->validate(["catatan.$id" => 'required|min:3|max:500'], ["catatan.$id.required" => 'Tulis alasan penolakan agar pegawai mengetahuinya.']);
        }
        app(BebasTugasService::class)->putuskan($bt, $setuju, $this->jabatan, auth()->user(), $this->catatan[$id] ?? null);
        unset($this->menunggu, $this->berjalan, $this->riwayatPutusan);
        Flux::toast(variant: $setuju ? 'success' : 'warning', text: $bt->user->name.': '.mb_strtolower($bt->jenisLabel()).' '.($setuju ? 'disetujui' : 'ditolak').'.');
    }
}; ?>

@php
    $tabs = array_filter([
        'ajukan' => $this->bolehAjukan ? 'Pengajuan saya' : null,
        'persetujuan' => $this->bolehPutus ? 'Persetujuan bawahan'.($this->menunggu->count() ? ' ('.$this->menunggu->count().')' : '') : null,
    ]);
    $ikonJenis = ['cuti' => 'sun', 'izin' => 'clock', 'sakit' => 'heart'];
@endphp
<div>
    <x-brief.hero kicker="Cuti · Izin · Sakit" title="Bebas Tugas">
        <span class="text-xs text-navy-200">Setelah disetujui atasan langsung, Anda tidak menerima instruksi harian dan tidak dinilai (harian, mingguan, bulanan) pada rentang tanggal tersebut.</span>
        @if (count($tabs) > 1)<x-brief.tabs :tabs="$tabs" :active="$tab" />@endif
    </x-brief.hero>

    <x-brief.page class="lg:max-w-5xl">
    @if ($tab === 'persetujuan' && $this->bolehPutus)
        <section class="flex flex-col gap-2.5">
            <h2 class="b-h2">Menunggu keputusan Anda · {{ $this->menunggu->count() }}</h2>
            @forelse ($this->menunggu as $b)
                <article class="b-card flex flex-col gap-2.5 border-gold-200" wire:key="m-{{ $b->id }}" data-pengajuan="{{ $b->id }}">
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 flex-col">
                            <span class="text-sm font-bold">{{ $b->user->name }}</span>
                            <span class="truncate text-xs text-muted">{{ $b->user->jabatan?->nama }}</span>
                        </div>
                        <x-brief.status tone="navy" class="shrink-0">{{ $b->jenisLabel() }}</x-brief.status>
                    </div>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px]">
                        <span class="flex items-center gap-1.5 font-semibold"><flux:icon name="calendar-days" class="size-4 text-muted" />{{ $b->rentangTeks() }}</span>
                        <span class="text-xs text-muted">diajukan {{ $b->created_at->translatedFormat('j M H.i') }}</span>
                    </div>
                    <p class="rounded-lg bg-surface px-3 py-2 text-[13px]">{{ $b->keterangan }}</p>
                    <a href="{{ route('bebas-tugas.bukti', $b) }}" target="_blank" class="flex w-fit items-center gap-1.5 text-xs font-semibold text-navy-700 underline">
                        <flux:icon name="paper-clip" variant="micro" class="size-3.5" /> Bukti: {{ \Illuminate\Support\Str::limit($b->bukti_nama, 40) }}
                    </a>
                    <input wire:model="catatan.{{ $b->id }}" class="b-input" placeholder="Catatan (wajib bila ditolak)">
                    @error("catatan.$b->id")<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" wire:click="putuskan({{ $b->id }}, false)" class="b-btn border border-red-200 bg-white text-red-700">Tolak</button>
                        <button type="button" wire:click="putuskan({{ $b->id }}, true)" class="b-btn-primary">Setujui</button>
                    </div>
                </article>
            @empty
                <x-brief.kosong icon="check-badge" judul="Tidak ada pengajuan yang menunggu">Pengajuan cuti, izin, atau sakit dari bawahan langsung Anda akan muncul di sini.</x-brief.kosong>
            @endforelse
        </section>

        <div class="grid gap-3 lg:grid-cols-2 lg:items-start lg:gap-5">
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Sedang & akan bebas tugas</h2>
                <span class="b-sub">Tidak muncul di daftar penerima instruksi dan tidak dinilai pada rentang ini.</span>
                @forelse ($this->berjalan as $b)
                    <div class="flex items-center justify-between gap-2 border-b border-line py-2 text-[13px] last:border-0">
                        <span class="flex min-w-0 flex-col"><b class="truncate">{{ $b->user->name }}</b><span class="truncate text-xs text-muted">{{ $b->rentangTeks() }}</span></span>
                        <x-brief.status :tone="$b->mulai->lte(today()) ? 'navy' : 'gray'" class="shrink-0">{{ $b->jenisLabel() }}{{ $b->mulai->lte(today()) ? ' · berjalan' : '' }}</x-brief.status>
                    </div>
                @empty
                    <span class="text-xs text-muted">Tidak ada bawahan yang sedang atau akan bebas tugas.</span>
                @endforelse
            </section>
            <section class="b-card flex flex-col gap-2">
                <h2 class="b-h2">Riwayat keputusan</h2>
                @forelse ($this->riwayatPutusan as $b)
                    <div class="flex items-start justify-between gap-2 border-b border-line py-2 text-xs last:border-0">
                        <span class="flex min-w-0 flex-col"><b class="text-[13px]">{{ $b->user->name }} · {{ $b->jenisLabel() }}</b><span class="text-muted">{{ $b->rentangTeks() }} · oleh {{ $b->pemutus?->name ?? '—' }}</span>
                            @if ($b->catatan_putusan)<span class="text-muted">Catatan: {{ $b->catatan_putusan }}</span>@endif</span>
                        <x-brief.status :tone="$b->statusTone()" class="shrink-0">{{ $b->statusLabel() }}</x-brief.status>
                    </div>
                @empty
                    <span class="text-xs text-muted">Belum ada riwayat.</span>
                @endforelse
            </section>
        </div>
    @elseif ($this->bolehAjukan)
        <div class="grid gap-3 lg:grid-cols-5 lg:items-start lg:gap-5">
            <form wire:submit="ajukan" class="b-card flex flex-col gap-3 lg:col-span-3">
                <div>
                    <h2 class="b-h2">Ajukan bebas tugas</h2>
                    <span class="b-sub">Ke atasan langsung: <b class="text-ink">{{ auth()->user()->jabatan->atasan?->nama }}</b>{{ auth()->user()->jabatan->atasan?->pelaksana() ? ' · '.auth()->user()->jabatan->atasan->pelaksana()->name : '' }}</span>
                </div>
                <div role="radiogroup" aria-label="Jenis" class="grid grid-cols-3 gap-2">
                    @foreach (\App\Models\BebasTugas::JENIS as $k => $l)
                        <button type="button" role="radio" aria-checked="{{ $jenis === $k ? 'true' : 'false' }}" wire:click="$set('jenis', '{{ $k }}')"
                            @class(['flex min-h-12 items-center justify-center gap-1.5 rounded-xl border text-sm font-bold transition',
                                    'border-navy-900 bg-navy-900 text-white' => $jenis === $k, 'border-line bg-white text-navy-900 hover:border-navy-300' => $jenis !== $k])>
                            <flux:icon :name="$ikonJenis[$k]" class="size-4" /> {{ $l }}
                        </button>
                    @endforeach
                </div>
                @error('jenis')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="b-label" for="mulai">Mulai</label>
                        <input id="mulai" type="date" wire:model="mulai" class="b-input">
                        @error('mulai')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label class="b-label" for="sampai">Sampai</label>
                        <input id="sampai" type="date" wire:model="sampai" class="b-input">
                        @error('sampai')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div>
                    <label class="b-label" for="keterangan">Keterangan</label>
                    <textarea id="keterangan" wire:model="keterangan" rows="3" class="b-input" placeholder="{{ ['cuti' => 'mis. Cuti tahunan, keperluan keluarga di Pekanbaru.', 'izin' => 'mis. Izin mengantar orang tua berobat.', 'sakit' => 'mis. Demam, istirahat sesuai surat keterangan dokter.'][$jenis] ?? '' }}"></textarea>
                    @error('keterangan')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <span class="b-label">Bukti foto / dokumen</span>
                    @if ($bukti && ! $errors->has('bukti'))
                        <div class="flex items-center gap-2 rounded-xl border border-green-200 bg-green-50 px-3 py-2.5 text-xs font-semibold text-green-800">
                            <flux:icon name="paper-clip" variant="micro" class="size-4 shrink-0" />
                            <span class="min-w-0 truncate">{{ $bukti->getClientOriginalName() }}</span>
                            <button type="button" wire:click="$set('bukti', null)" class="ms-auto shrink-0 text-red-700" aria-label="Hapus bukti">✕</button>
                        </div>
                    @else
                        <label class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-line-strong bg-white px-3 text-[13px] font-semibold text-navy-900 hover:border-navy-300">
                            <flux:icon name="camera" class="size-5" />
                            <span wire:loading.remove wire:target="bukti">Ambil foto atau pilih berkas (JPG/PNG/PDF/Word ≤ 5 MB)</span>
                            <span wire:loading wire:target="bukti">Mengunggah…</span>
                            <input type="file" wire:model="bukti" class="sr-only" accept="image/*,.pdf,.doc,.docx">
                        </label>
                    @endif
                    @error('bukti')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                </div>
                <button type="submit" wire:loading.attr="disabled" class="b-btn-primary h-[50px] text-base">Kirim pengajuan</button>
            </form>

            <section class="b-card flex flex-col gap-2 lg:col-span-2">
                <h2 class="b-h2">Pengajuan saya</h2>
                @forelse ($this->milikSaya as $b)
                    <div class="flex flex-col gap-1 border-b border-line py-2.5 last:border-0" wire:key="s-{{ $b->id }}" data-milik="{{ $b->id }}">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[13px] font-bold">{{ $b->jenisLabel() }}</span>
                            <x-brief.status :tone="$b->statusTone()">{{ $b->statusLabel() }}</x-brief.status>
                        </div>
                        <span class="text-xs text-muted">{{ $b->rentangTeks() }}</span>
                        <span class="text-xs text-muted">{{ \Illuminate\Support\Str::limit($b->keterangan, 90) }}</span>
                        @if ($b->status !== 'menunggu' && $b->status !== 'dibatalkan')
                            <span class="text-[11px] text-muted">{{ ucfirst($b->statusLabel()) }} {{ $b->diputus_at?->translatedFormat('j M H.i') }} oleh {{ $b->pemutus?->name ?? $b->atasanJabatan?->nama }}{{ $b->catatan_putusan ? ' · '.$b->catatan_putusan : '' }}</span>
                        @endif
                        <div class="flex items-center gap-3">
                            <a href="{{ route('bebas-tugas.bukti', $b) }}" target="_blank" class="text-xs font-semibold text-navy-700 underline">Lihat bukti</a>
                            @if ($b->status === 'menunggu')
                                <button type="button" wire:click="batalkan({{ $b->id }})" wire:confirm="Batalkan pengajuan ini?" class="text-xs font-bold text-red-700">Batalkan</button>
                            @endif
                        </div>
                    </div>
                @empty
                    <span class="text-xs text-muted">Belum ada pengajuan.</span>
                @endforelse
            </section>
        </div>
    @else
        <x-brief.kosong icon="pause-circle" judul="Pengajuan bebas tugas tidak tersedia">
            Pengajuan bebas tugas ditujukan kepada atasan langsung. Jabatan Anda tidak memiliki atasan di struktur BRIEF.
        </x-brief.kosong>
    @endif
    </x-brief.page>
</div>
