@props(['tugas', 'ringkas' => false])
{{-- Jejak tugas berjenjang: pemilik pertama → diteruskan ke bawahan → … beserta status tiap jenjang --}}
@php
    $rantai = $tugas->rantai();
    $nada = ['green' => 'bg-green-100 text-green-800', 'gold' => 'bg-gold-50 text-gold-800', 'red' => 'bg-red-50 text-red-700', 'navy' => 'bg-navy-100 text-navy-900', 'gray' => 'bg-surface text-muted'];
@endphp
<ol {{ $attributes->class('flex flex-col gap-1') }} data-jejak="{{ $tugas->id }}">
    @foreach ($rantai as $i => $t)
        @php
            [$label, $tone] = $t->statusPantau();
            $nama = $t->pic_user_id ? $t->picUser?->name : ($t->picJabatan?->pelaksana()?->name ?? '—');
            $ket = $t->pic_user_id ? null : ($t->picJabatan?->nama_tim ?: $t->picJabatan?->nama);
        @endphp
        <li class="flex items-start gap-2 text-xs" style="padding-left: {{ min($i, 4) * 12 }}px">
            <span class="mt-0.5 shrink-0 text-muted">{{ $i ? '↳' : '•' }}</span>
            <span class="min-w-0 flex-1"><b class="text-ink">{{ $nama }}</b>@if ($ket && ! $ringkas)<span class="text-muted"> · {{ $ket }}</span>@endif</span>
            <span class="b-chip shrink-0 {{ $nada[$tone] ?? $nada['gray'] }}">{{ $label }}</span>
        </li>
    @endforeach
</ol>
