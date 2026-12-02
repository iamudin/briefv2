{{-- Ringkasan setup jabatan (F1–F5). $s = SetupJabatan --}}
@php $s?->loadMissing('jabatan.unit', 'jabatan.atasan', 'butir.pic', 'rhks', 'plh'); @endphp
@if ($s)
<div class="grid gap-3 lg:grid-cols-2 lg:gap-5">
    <section class="b-card flex flex-col gap-2">
        <h2 class="b-h2">F1–F2 · Profil, bawahan, tim</h2>
        <div class="text-sm font-bold">{{ $s->jabatan->nama }}</div>
        <div class="text-xs text-muted">{{ $s->jabatan->jenjang->label() }} · {{ $s->jabatan->unit->nama }} · Atasan: {{ $s->jabatan->atasan?->nama ?? '—' }}</div>
        <div class="text-xs"><b>Dasar:</b> {{ $s->dasar_penetapan ?: '—' }}</div>
        <div class="text-xs"><b>Bawahan langsung:</b> {{ \App\Models\Jabatan::whereIn('id', $s->bawahan_ids ?? [])->pluck('nama')->implode(', ') ?: '—' }}</div>
        <div class="text-xs"><b>Tim kerja:</b> {{ collect($s->tim_kerja ?? [])->map(fn ($t) => $t['nama'].' ('.($t['anggota'] ?? 0).')')->implode(', ') ?: '—' }}</div>
        <div class="text-xs"><b>Pengganti (Plh):</b> {{ $s->plh?->name ?? '—' }} · <b>Terbit otomatis:</b> {{ $s->auto_terbit ? 'Aktif' : 'Nonaktif' }}</div>
    </section>
    <section class="b-card flex flex-col gap-2">
        <h2 class="b-h2">F4 · Kaskade kinerja</h2>
        @forelse ($s->rhks as $r)
            <div class="rounded-xl bg-surface p-3 text-xs">
                <div class="b-kicker text-muted">RHK atasan</div><div>{{ $r->rhk_atasan }}</div>
                <div class="b-kicker mt-1.5 text-green-800">RHK saya</div><div class="font-semibold">{{ $r->rhk_saya }}</div>
                <div class="mt-1.5 flex justify-between"><span>Indikator: <b>{{ $r->indikator }}</b></span><span>Target: <b>{{ $r->target_bulanan }}</b></span></div>
            </div>
        @empty <span class="text-xs text-muted">Belum diisi.</span> @endforelse
    </section>
    <section class="b-card flex flex-col gap-2 lg:col-span-2">
        <h2 class="b-h2">F3 · Fungsi dan butir tugas rutin ({{ $s->butir->count() }})</h2>
        <p class="text-[13px]">{{ $s->fungsi }}</p>
        <div class="overflow-x-auto">
            <table class="b-table min-w-[560px]">
                <thead><tr><th>Uraian</th><th>Frekuensi</th><th>Output</th><th>PIC</th><th>Tenggat</th></tr></thead>
                <tbody>
                    @foreach ($s->butir as $b)
                        <tr><td class="font-semibold">{{ $b->uraian }}</td><td>{{ $b->frekuensiLabel() }}</td><td>{{ $b->output }}</td><td>{{ $b->pic?->nama ?? '—' }}</td><td>{{ $b->tenggat }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
</div>
@endif
