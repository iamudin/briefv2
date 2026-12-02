<?php

use App\Models\AuditLog;
use App\Models\Notifikasi;
use App\Models\SetupJabatan;
use App\Support\Akses;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Tinjau Setup')] class extends Component {
    public SetupJabatan $setup;
    public string $catatan = '';

    public function mount(SetupJabatan $setup): void
    {
        $this->setup = $setup->load('jabatan.atasan');
        $boleh = Akses::jabatan()?->id === $setup->jabatan->atasan_id || Akses::boleh('progres-setup');
        abort_unless($boleh, 403);
    }

    public function penyetuju(): bool
    {
        // Hanya pemegang jabatan atasan (definitif / Plh) yang dapat menyetujui
        return Akses::jabatan()?->id === $this->setup->jabatan->atasan_id;
    }

    public function setujui(): void
    {
        abort_unless($this->penyetuju() && $this->setup->status === 'diajukan', 403);
        SetupJabatan::where('jabatan_id', $this->setup->jabatan_id)->where('status', 'disetujui')->update(['status' => 'arsip']);
        $this->setup->update([
            'status' => 'disetujui', 'disetujui_at' => now(), 'penyetuju_jabatan_id' => Akses::jabatan()->id,
            'penyetuju_user_id' => auth()->id(), 'catatan_penyetuju' => $this->catatan ?: null,
        ]);
        Notifikasi::kirim($this->setup->jabatan, null, 'Setup jabatan disetujui', 'Versi '.$this->setup->versi.' berlaku. Tugas rutin terbit mulai besok pagi.', route('setup'), 'setup');
        AuditLog::catat('setup_disetujui', $this->setup);
        Flux::toast(variant: 'success', text: 'Setup disetujui.');
        $this->redirectRoute('setup.progres', navigate: true);
    }

    public function kembalikan(): void
    {
        abort_unless($this->penyetuju() && $this->setup->status === 'diajukan', 403);
        $this->validate(['catatan' => 'required|min:5|max:500'], [], ['catatan' => 'catatan']);
        $this->setup->update(['status' => 'ditolak', 'catatan_penyetuju' => $this->catatan, 'penyetuju_jabatan_id' => Akses::jabatan()->id, 'penyetuju_user_id' => auth()->id()]);
        Notifikasi::kirim($this->setup->jabatan, null, 'Setup jabatan dikembalikan', $this->catatan, route('setup'), 'setup');
        AuditLog::catat('setup_dikembalikan', $this->setup);
        Flux::toast(variant: 'warning', text: 'Setup dikembalikan untuk diperbaiki.');
        $this->redirectRoute('setup.progres', navigate: true);
    }
}; ?>

<div>
    <x-brief.hero :kicker="'Versi '.$setup->versi.' · '.\App\Models\SetupJabatan::STATUS[$setup->status]" :title="'Tinjau: '.$setup->jabatan->nama" :back="route('setup.progres')" />
    <x-brief.page>
        @include('partials.setup-ringkas', ['s' => $setup])
        @if ($this->penyetuju() && $setup->status === 'diajukan')
            <section class="b-card flex flex-col gap-2.5 lg:max-w-2xl">
                <label class="b-h2" for="catatan">Catatan untuk pengisi</label>
                <textarea id="catatan" wire:model="catatan" rows="2" class="b-input" placeholder="Wajib bila dikembalikan"></textarea>
                @error('catatan')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                <div class="grid grid-cols-2 gap-2">
                    <button wire:click="kembalikan" class="b-btn border border-red-200 bg-white text-red-700">Kembalikan</button>
                    <button wire:click="setujui" class="b-btn-primary">Setujui</button>
                </div>
            </section>
        @elseif ($setup->status === 'diajukan')
            <p class="text-xs text-muted">Persetujuan dilakukan oleh {{ $setup->jabatan->atasan?->nama }}.</p>
        @endif
    </x-brief.page>
</div>
