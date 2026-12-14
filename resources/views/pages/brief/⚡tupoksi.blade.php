<?php

use App\Models\ButirTugasRutin;
use App\Models\Tugas;
use App\Services\TugasService;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Tupoksi Saya')] class extends Component {
    public string $uraian = '';
    public string $output = '';
    public string $tenggat = '14.30';

    #[Computed]
    public function jabatan()
    {
        return Akses::jabatan()?->load('atasan', 'unit');
    }

    /** Butir tugas pokok aktif pada jabatan saya (dikelola admin di Master Data → Tupoksi). */
    #[Computed]
    public function butir()
    {
        return $this->jabatan ? ButirTugasRutin::aktif()->where('pic_jabatan_id', $this->jabatan->id)->orderBy('urutan')->orderBy('id')->get() : collect();
    }

    #[Computed]
    public function dipilih()
    {
        return Tugas::milik(auth()->user(), $this->jabatan)->where('tanggal', today()->toDateString())
            ->whereNotNull('butir_rutin_id')->whereNotIn('status', ['batal', 'dialihkan'])->get()->keyBy('butir_rutin_id');
    }

    #[Computed]
    public function inisiatif()
    {
        return Tugas::milik(auth()->user(), $this->jabatan)->where('sumber', 'inisiatif')->with('laporanTerakhir')
            ->where('tanggal', '>=', now()->subDays(14)->toDateString())->latest()->limit(8)->get();
    }

    public function pilih(int $butirId): void
    {
        $butir = $this->butir->firstWhere('id', $butirId);
        abort_unless($butir, 404);
        $ada = $this->dipilih[$butirId] ?? null;
        if ($ada) {
            if ($ada->status === 'baru' && $ada->laporans()->doesntExist()) {
                $ada->update(['status' => 'batal']);
                Flux::toast(text: 'Dihapus dari rencana kerja hari ini.');
            } else {
                Flux::toast(variant: 'warning', text: 'Tugas ini sudah dilaporkan, tidak bisa dibatalkan.');
            }
        } else {
            // Pernah dipilih lalu dibatalkan hari ini? Pulihkan, jangan dianggap "sudah ada".
            $batal = Tugas::milik(auth()->user(), $this->jabatan)->where('tanggal', today()->toDateString())
                ->where('butir_rutin_id', $butirId)->where('status', 'batal')->first();
            if ($batal) {
                $batal->update(['status' => 'baru']);
            } else {
                app(TugasService::class)->terbitkanButir($butir, $this->jabatan->atasan, today(), $this->jabatan->isPejabat() ? null : auth()->user());
            }
            Flux::toast(variant: 'success', text: 'Ditambahkan ke rencana kerja hari ini.');
        }
        unset($this->dipilih);
    }

    /** Tugas inisiatif langsung aktif tanpa persetujuan atasan; hanya berlaku hari ini. */
    public function tambahInisiatif(): void
    {
        $this->validate([
            'uraian' => 'required|min:8|max:250',
            'output' => 'nullable|max:120',
            'tenggat' => ['required', 'regex:/^\d{2}[.:]\d{2}$/'],
        ], [], ['uraian' => 'uraian tugas']);
        app(TugasService::class)->tambahInisiatif($this->jabatan, auth()->user(), [
            'judul' => $this->uraian, 'output' => $this->output ?: null, 'tenggat' => str_replace(':', '.', $this->tenggat),
        ]);
        $this->reset('uraian', 'output');
        unset($this->inisiatif);
        Flux::toast(variant: 'success', text: 'Masuk ke tugas hari ini. Laporkan sebelum hari ini berakhir.');
    }
}; ?>

@php $jab = $this->jabatan; @endphp
<div>
    <x-brief.hero kicker="Rencana kerja hari ini" title="Tupoksi Saya" :back="route('hari-ini')" :badge="$this->dipilih->count().' tugas dipilih'" />

    <x-brief.page class="lg:grid lg:grid-cols-5 lg:items-start">
        <div class="flex flex-col gap-3 lg:col-span-3 lg:gap-5">
            <section class="b-card flex flex-col gap-1.5">
                <span class="text-[15px] font-bold">{{ $jab->nama }}</span>
                <span class="text-xs text-muted">{{ $jab->unit->nama }} · Atasan: {{ $jab->atasan?->nama ?? '—' }}</span>
                @if ($jab->atasan?->fungsi)
                    <p class="mt-1 text-[13px] leading-relaxed"><b>Fungsi unit:</b> {{ $jab->atasan->fungsi }}</p>
                @endif
            </section>

            <section class="b-card flex flex-col gap-2.5">
                <div>
                    <h2 class="b-h2">Tugas pokok</h2>
                    <span class="b-sub">Pilih yang akan dikerjakan hari ini, tanpa menunggu perintah.</span>
                </div>
                @forelse ($this->butir as $b)
                    @php $on = isset($this->dipilih[$b->id]); @endphp
                    <div @class(['flex items-center gap-3 rounded-xl border px-3 py-2.5', 'border-green-200 bg-green-50' => $on, 'border-line' => ! $on])>
                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span class="text-sm font-semibold leading-snug">{{ $b->uraian }}</span>
                            <span class="text-xs text-muted">{{ $b->frekuensiLabel() }} · tenggat {{ $b->tenggat }}{{ $b->output ? ' · output: '.$b->output : '' }}{{ $b->kode_rhk ? ' · RHK '.$b->kode_rhk : '' }}</span>
                        </div>
                        <button type="button" wire:click="pilih({{ $b->id }})" wire:loading.attr="disabled"
                            @class(['min-h-9 shrink-0 rounded-[10px] border px-3 text-xs font-bold', 'border-green-600 bg-green-600 text-white' => $on, 'border-line-strong bg-white text-navy-900' => ! $on])>
                            {{ $on ? 'Dipilih' : '+ Pilih' }}
                        </button>
                    </div>
                @empty
                    <x-brief.kosong icon="document-text" judul="Tupoksi belum tersedia">
                        Tupoksi jabatan Anda belum diisi. Hubungi Admin Sekretariat untuk melengkapinya.
                    </x-brief.kosong>
                @endforelse
                <span class="text-[11px] text-muted">Dikelola Admin Sekretariat sesuai Anjab/ABK. Butir harian terbit otomatis setiap pagi.</span>
            </section>
        </div>

        <div class="flex flex-col gap-3 lg:col-span-2 lg:gap-5">
            <section class="b-card flex flex-col gap-2.5">
                <div>
                    <h2 class="b-h2">Tugas inisiatif</h2>
                    <span class="b-sub">Punya ide kerja yang berguna? Langsung masuk ke tugas hari ini, tanpa menunggu persetujuan. Hanya bisa dilaporkan hari ini.</span>
                </div>
                <form wire:submit="tambahInisiatif" class="flex flex-col gap-2.5">
                    <div>
                        <label class="b-label" for="uraian">Uraian tugas</label>
                        <textarea id="uraian" wire:model="uraian" rows="2" class="b-input" placeholder="mis. Susun daftar pertanyaan pemohon yang paling sering muncul"></textarea>
                        @error('uraian')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <div class="col-span-2">
                            <label class="b-label" for="output">Output</label>
                            <input id="output" wire:model="output" class="b-input" placeholder="mis. Dokumen FAQ">
                        </div>
                        <div>
                            <label class="b-label" for="tenggat">Tenggat</label>
                            <input id="tenggat" wire:model="tenggat" class="b-input" placeholder="14.30">
                        </div>
                    </div>
                    <button class="b-btn-navy" type="submit">Tambah ke tugas hari ini</button>
                </form>
            </section>

            @if ($this->inisiatif->isNotEmpty())
                <section class="b-card flex flex-col gap-2">
                    <h2 class="b-h2">Riwayat inisiatif (14 hari)</h2>
                    @foreach ($this->inisiatif as $t)
                        <div class="flex items-start justify-between gap-2 border-b border-line pb-2 last:border-0 last:pb-0">
                            <div class="min-w-0"><div class="text-sm font-semibold">{{ $t->judul }}</div><div class="text-xs text-muted">{{ $t->tanggal->translatedFormat('j M') }}</div></div>
                            @php
                                [$label, $tone] = match (true) {
                                    $t->status_inisiatif === 'ditolak' => ['Ditolak', 'red'],
                                    $t->status === 'tuntas' => ['Tuntas', 'green'],
                                    $t->status === 'dilaporkan' => ['Menunggu verifikasi', 'navy'],
                                    $t->status === 'dikembalikan' => ['Dikembalikan', 'red'],
                                    $t->status === 'dialihkan' => ['Diteruskan', 'navy'],
                                    $t->laporanTerakhir !== null => [\App\Models\Laporan::HASIL[$t->laporanTerakhir->status_hasil], 'gold'],
                                    $t->status === 'baru' && $t->tanggal->isToday() => ['Lapor hari ini', 'gold'],
                                    default => ['Tidak dilaporkan', 'gray'],
                                };
                            @endphp
                            <x-brief.status :tone="$tone" class="shrink-0">{{ $label }}</x-brief.status>
                        </div>
                    @endforeach
                </section>
            @endif
        </div>
    </x-brief.page>
</div>
