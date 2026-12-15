<?php

use App\Models\AuditLog;
use App\Models\Pengaturan;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Jam & Target')] class extends Component {
    public array $nilai = [];

    public function mount(): void
    {
        foreach (array_keys(Pengaturan::BAWAAN) as $k) {
            $this->nilai[str_replace('.', '__', $k)] = Pengaturan::get($k);
        }
    }

    public function simpan(): void
    {
        $rules = [];
        foreach (Pengaturan::BAWAAN as $k => [$v, $l, $grup]) {
            $rules['nilai.'.str_replace('.', '__', $k)] = match ($grup) {
                'jam' => ['required', 'regex:/^([01]\d|2[0-3])[.:][0-5]\d$/'],
                'teks' => 'required|string|min:10|max:1000',
                default => 'required|integer|min:0|max:1000',
            };
        }
        $this->validate($rules, ['regex' => 'Format jam HH.MM']);
        $ubah = [];
        foreach (Pengaturan::BAWAAN as $k => [$v, $l, $grup]) {
            $isi = trim((string) $this->nilai[str_replace('.', '__', $k)]);
            $baru = $grup === 'jam' ? str_replace(':', '.', $isi) : $isi;
            if ($baru !== Pengaturan::get($k)) {
                $ubah[$k] = [Pengaturan::get($k), $baru];
                Pengaturan::set($k, $baru);
            }
        }
        AuditLog::catat('ubah_pengaturan', null, $ubah);
        Flux::toast(variant: 'success', text: count($ubah).' pengaturan diperbarui.');
    }
}; ?>

<div>
    <x-brief.hero kicker="Ditetapkan Kepala Dinas · berlaku untuk seluruh pegawai" title="Jam Batas, Aturan & Target" />
    <x-brief.page>
        <form wire:submit="simpan" class="grid gap-3 lg:grid-cols-3 lg:gap-5">
            @foreach (['jam' => 'Jam batas berjenjang', 'aturan' => 'Aturan', 'target' => 'Target indikator (%)'] as $g => $judul)
                <section class="b-card flex flex-col gap-2.5">
                    <h2 class="b-h2">{{ $judul }}</h2>
                    @foreach (\App\Models\Pengaturan::BAWAAN as $k => [$v, $label, $grup])
                        @continue($grup !== $g)
                        @php $key = str_replace('.', '__', $k); @endphp
                        <div class="grid grid-cols-[1fr_6rem] items-center gap-2">
                            <label class="text-[13px]" for="{{ $key }}">{{ $label }}</label>
                            <input id="{{ $key }}" wire:model="nilai.{{ $key }}" class="b-input text-right">
                        </div>
                        @error('nilai.'.$key)<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    @endforeach
                </section>
            @endforeach
            <section class="b-card flex flex-col gap-2.5 lg:col-span-3">
                <h2 class="b-h2">Arahan otomatis</h2>
                <p class="text-xs text-muted">Bila sampai pukul {{ \App\Models\Pengaturan::get('jam.batas_kadis') }} Kepala Dinas belum mengirim arahan, teks ini dikirim otomatis sebagai arahan umum. Eselon III / IV yang belum memberi tugas sampai batasnya (atau sedang bebas tugas) meneruskan arahan atasannya secara otomatis ke bawahan.</p>
                <textarea id="nilai__teks__arahan_otomatis" wire:model="nilai.teks__arahan_otomatis" rows="3" class="b-input" aria-label="Arahan umum otomatis"></textarea>
                @error('nilai.teks__arahan_otomatis')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
            </section>
            <div class="flex items-center justify-between gap-3 lg:col-span-3">
                <p class="text-[11px] text-muted">Sesuaikan dengan Perbup/SE Bupati tentang jam kerja dan apel. Perubahan tercatat di log audit.</p>
                <button class="b-btn-primary min-w-40">Simpan</button>
            </div>
        </form>
    </x-brief.page>
</div>
