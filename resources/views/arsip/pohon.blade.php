{{-- Pohon disposisi berjenjang (rekursif) --}}
<ul @class(['flex flex-col gap-2', 'mt-2 ml-3 border-l-2 border-dashed border-line-strong pl-3' => $depth])>
    @foreach ($pohon->get($parentId, collect()) as $d)
        <li wire:key="d-{{ $d->id }}">
            <div @class(['rounded-xl border p-2.5', 'border-gold-500 bg-gold-50' => $mine?->id === $d->id, 'border-line' => $mine?->id !== $d->id])>
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <div class="text-sm font-semibold">{{ $d->penerimaNama() }}</div>
                        <div class="text-[11px] text-muted">{{ $d->penerimaKet() }} · dari {{ $d->dariJabatan?->nama }} · {{ $d->created_at->format('d/m H.i') }}</div>
                    </div>
                    <x-brief.status :tone="$d->statusTone()">{{ $d->statusLabel() }}</x-brief.status>
                </div>
                @if ($d->parent_id && $d->catatan)<p class="mt-1.5 rounded-lg bg-surface px-2.5 py-1.5 text-xs"><b>Catatan:</b> {{ $d->catatan }}</p>@endif
                @if ($d->balasan)<p class="mt-1.5 rounded-lg bg-navy-50 px-2.5 py-1.5 text-xs"><b>Balasan</b> ({{ $d->dibalas_at?->format('d/m H.i') }}): {{ $d->balasan }}</p>@endif
                <div class="mt-1 flex flex-wrap items-center gap-1.5 text-[10px] text-muted">
                    <span>Dibaca {{ $d->dibaca_at?->format('d/m H.i') ?? '—' }} · Selesai {{ $d->selesai_at?->format('d/m H.i') ?? '—' }}</span>
                    <x-brief.wa :pesan="$d->whatsappUntuk()" />
                </div>
            </div>
            @include('arsip.pohon', ['parentId' => $d->id, 'depth' => $depth + 1])
        </li>
    @endforeach
</ul>
