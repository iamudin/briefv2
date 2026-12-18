<?php

use App\Models\SuratMasuk;
use App\Services\EArsipService;
use App\Support\Akses;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/** Input / ubah surat masuk oleh Operator Surat (atau pemaraf sebelum diparaf). */
new #[Title('Input Surat Masuk')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public ?SuratMasuk $surat = null;

    public string $nomor_surat = '';
    public string $tanggal_surat = '';
    public string $tanggal_terima = '';
    public string $pengirim = '';
    public string $perihal = '';
    public string $sifat = 'biasa';
    public $file;

    public function mount(?SuratMasuk $surat = null): void
    {
        if ($surat?->exists) {
            abort_unless(EArsipService::bolehUbah(auth()->user(), Akses::jabatan(), $surat), 403, 'Surat yang sudah diparaf tidak dapat diubah.');
            $this->surat = $surat;
            $this->fill([
                'nomor_surat' => $surat->nomor_surat,
                'tanggal_surat' => $surat->tanggal_surat->toDateString(),
                'tanggal_terima' => $surat->tanggal_terima->toDateString(),
                'pengirim' => $surat->pengirim,
                'perihal' => $surat->perihal,
                'sifat' => $surat->sifat,
            ]);
        } else {
            abort_unless(Akses::boleh('earsip-input'), 403, 'Hanya Operator Surat yang dapat menginput surat masuk.');
            $this->surat = null;
            $this->tanggal_terima = today()->toDateString();
        }
    }

    public function simpan(EArsipService $svc): void
    {
        $data = $this->validate([
            'nomor_surat' => 'required|string|max:150',
            'tanggal_surat' => 'required|date|before_or_equal:tanggal_terima',
            'tanggal_terima' => 'required|date|before_or_equal:today',
            'pengirim' => 'required|string|max:200',
            'perihal' => 'required|string|max:1000',
            'sifat' => ['required', Rule::in(array_keys(SuratMasuk::SIFAT))],
            'file' => [$this->surat ? 'nullable' : 'required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
        ], [], [
            'nomor_surat' => 'nomor surat', 'tanggal_surat' => 'tanggal surat', 'tanggal_terima' => 'tanggal terima',
            'pengirim' => 'surat dari', 'perihal' => 'perihal', 'sifat' => 'sifat', 'file' => 'file surat',
        ]);
        unset($data['file']);

        if ($this->surat) {
            $svc->ubah(auth()->user(), Akses::jabatan(), $this->surat, $data, $this->file);
            Flux::toast(variant: 'success', text: 'Surat diperbarui.');
            $this->redirectRoute('arsip.show', $this->surat, navigate: true);

            return;
        }

        $surat = $svc->simpan(auth()->user(), $data, $this->file);
        Flux::toast(variant: 'success', text: "Surat tersimpan dengan No. Agenda {$surat->no_agenda} dan diteruskan untuk paraf.");
        $this->redirectRoute('arsip.show', $surat, navigate: true);
    }

    public function with(): array
    {
        $verifikator = $this->surat?->verifikatorJabatan ?? auth()->user()->jabatan?->atasan;
        $verifikator?->loadMissing('pegawai');

        return [
            'agenda' => $this->surat?->no_agenda ?? EArsipService::noAgendaBerikut(),
            'verifikator' => $verifikator,
        ];
    }
}; ?>

<div>
    <x-brief.hero :kicker="'E-Arsip · '.($surat ? 'No. Agenda '.$surat->no_agenda : 'Surat masuk baru')" :title="$surat ? 'Ubah Surat Masuk' : 'Input Surat Masuk'" :back="$surat ? route('arsip.show', $surat) : route('arsip.index')" />

    <x-brief.page class="lg:max-w-3xl">
        <form wire:submit="simpan" class="b-card grid gap-3 sm:grid-cols-2">
            <div class="flex items-center justify-between gap-3 rounded-xl bg-surface p-3 sm:col-span-2">
                <div>
                    <div class="b-kicker text-muted">No. Agenda (otomatis)</div>
                    <div class="font-mono text-lg font-bold text-navy-900">{{ $agenda }}</div>
                </div>
                <div class="text-right text-[11px] text-muted">Diparaf oleh<br><b class="text-ink">{{ $verifikator?->nama ?? '—' }}</b> · {{ $verifikator?->pemegang()?->name ?? 'kosong' }}</div>
            </div>

            <div class="sm:col-span-2">
                <label class="b-label" for="pengirim">Surat dari</label>
                <input id="pengirim" wire:model="pengirim" class="b-input" placeholder="Instansi / pengirim">
                @error('pengirim')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="b-label" for="nomor_surat">Nomor surat</label>
                <input id="nomor_surat" wire:model="nomor_surat" class="b-input">
                @error('nomor_surat')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="b-label" for="tanggal_surat">Tanggal surat</label>
                <input id="tanggal_surat" type="date" wire:model="tanggal_surat" class="b-input">
                @error('tanggal_surat')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label class="b-label" for="tanggal_terima">Tanggal diterima</label>
                <input id="tanggal_terima" type="date" wire:model="tanggal_terima" max="{{ today()->toDateString() }}" class="b-input">
                @error('tanggal_terima')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <span class="b-label">Sifat</span>
                <div class="grid grid-cols-2 gap-1.5">
                    @foreach (\App\Models\SuratMasuk::SIFAT as $k => $label)
                        <label @class(['flex cursor-pointer items-center gap-2 rounded-xl border px-2.5 py-2 text-xs font-bold', 'border-navy-900 bg-navy-50 text-navy-900' => $sifat === $k, 'border-line-strong' => $sifat !== $k])>
                            <input type="radio" wire:model.live="sifat" value="{{ $k }}" class="accent-navy-900">{{ $label }}
                        </label>
                    @endforeach
                </div>
                @error('sifat')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="sm:col-span-2">
                <label class="b-label" for="perihal">Perihal</label>
                <textarea id="perihal" wire:model="perihal" rows="3" class="b-input"></textarea>
                @error('perihal')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <div class="flex flex-col gap-1 sm:col-span-2">
                <span class="b-label">File surat (PDF/JPG/PNG/WEBP, maks 10 MB){{ $surat ? ' — kosongkan bila tidak diganti' : '' }}</span>
                <label class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl border border-dashed border-line-strong text-sm font-bold text-navy-900 hover:bg-navy-50">
                    <flux:icon name="paper-clip" class="size-5" /> {{ $file ? 'Ganti file' : 'Pilih file surat' }}
                    <input type="file" wire:model="file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="hidden">
                </label>
                <span wire:loading wire:target="file" class="text-xs font-semibold text-navy-900">Mengunggah…</span>
                @if ($file && ! $errors->has('file'))<span class="text-xs font-semibold text-green-800">Siap: {{ $file->getClientOriginalName() }}</span>@endif
                @if ($surat)<span class="text-xs text-muted">File saat ini: {{ $surat->file_nama }}</span>@endif
                @error('file')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <button class="b-btn-gold sm:col-span-2" wire:loading.attr="disabled" wire:target="simpan,file">{{ $surat ? 'Simpan perubahan' : 'Simpan & teruskan untuk paraf' }}</button>
        </form>
    </x-brief.page>
</div>
