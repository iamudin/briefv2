<?php

use App\Models\AuditLog;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Log Audit')] class extends Component {
    use WithPagination;

    public string $aksi = '';

    #[Computed]
    public function log()
    {
        return AuditLog::with('user', 'jabatan')->when($this->aksi, fn ($q) => $q->where('aksi', $this->aksi))->latest('created_at')->paginate(30);
    }
}; ?>

<div>
    <x-brief.hero kicker="Termasuk setiap akses data lokasi" title="Log Audit" />
    <x-brief.page>
        <select wire:model.live="aksi" class="b-input lg:w-72"><option value="">Semua aksi</option>@foreach (\App\Models\AuditLog::distinct()->orderBy('aksi')->pluck('aksi') as $a)<option>{{ $a }}</option>@endforeach</select>
        <section class="overflow-x-auto rounded-2xl border border-line bg-white">
            <table class="b-table min-w-[720px]">
                <thead><tr><th>Waktu</th><th>Pengguna · jabatan</th><th>Aksi</th><th>Subjek</th><th>IP</th></tr></thead>
                <tbody>
                    @forelse ($this->log as $l)
                        <tr><td class="text-xs whitespace-nowrap">{{ $l->created_at->format('d/m/Y H.i') }}</td><td class="text-xs"><b>{{ $l->user?->name ?? 'sistem' }}</b><br>{{ $l->jabatan?->nama }}</td>
                            <td class="text-xs font-semibold">{{ $l->aksi }}</td><td class="text-xs">{{ $l->subjek_type }} {{ $l->subjek_id }}</td><td class="text-xs">{{ $l->ip }}</td></tr>
                    @empty
                        <tr><td colspan="5" class="py-6 text-center text-muted">Belum ada log.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
        {{ $this->log->links() }}
    </x-brief.page>
</div>
