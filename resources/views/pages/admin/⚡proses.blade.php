<?php

use App\Models\AuditLog;
use App\Services\ProsesService;
use Flux\Flux;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Proses Terjadwal')] class extends Component {
    public function jalankan(string $k): void
    {
        abort_unless(array_key_exists($k, ProsesService::daftar()), 404);
        $hasil = app(ProsesService::class)->jalankan($k);
        AuditLog::catat('jalankan_proses', null, ['proses' => $k, 'hasil' => $hasil]);
        Flux::toast(variant: 'success', text: $hasil);
    }
}; ?>

<div>
    <x-brief.hero kicker="Super Admin · berjalan otomatis lewat scheduler" title="Proses Terjadwal" />
    <x-brief.page class="lg:max-w-4xl">
        <section class="rounded-2xl border border-gold-200 bg-gold-50 p-4 text-[13px] text-gold-800">
            Di server, aktifkan cron: <code class="rounded bg-white px-1.5 py-0.5">* * * * * cd /path/brief && php artisan schedule:run</code>. Tombol di bawah menjalankan proses secara manual (mis. untuk uji coba).
        </section>
        <section class="b-card flex flex-col">
            @foreach (\App\Services\ProsesService::daftar() as $k => [$label, $jam])
                @php $last = Cache::get('proses.'.$k); @endphp
                <div class="flex items-center gap-3 border-b border-line py-3 last:border-0">
                    <div class="flex min-w-0 flex-1 flex-col">
                        <span class="text-sm font-bold">{{ $label }}</span>
                        <span class="text-xs text-muted">Jadwal: {{ str_starts_with($jam, 'jam.') ? \App\Models\Pengaturan::get($jam) : $jam }}{{ $last ? ' · terakhir '.\Illuminate\Support\Carbon::parse($last['waktu'])->format('d/m H.i').' — '.$last['hasil'] : '' }}</span>
                    </div>
                    <button wire:click="jalankan('{{ $k }}')" wire:confirm="Jalankan '{{ $label }}' sekarang?" class="b-btn-outline min-h-9 shrink-0 text-xs">Jalankan</button>
                </div>
            @endforeach
        </section>
    </x-brief.page>
</div>
