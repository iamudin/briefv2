@props(['pct' => 0, 'status' => 'ok', 'size' => 76, 'label' => null])
@php
    $c = match ($status) { 'ok' => '#147346', 'dekat' => '#D19C2D', default => '#B3261E' };
    $p = max(0, min(100, (int) $pct));
@endphp
<div {{ $attributes->class('relative shrink-0 rounded-full') }} style="width: {{ $size }}px; height: {{ $size }}px; background: conic-gradient({{ $c }} {{ $p * 3.6 }}deg, #E2E5EA 0);" role="img" aria-label="{{ $label ?? $p.' persen' }}">
    <div class="absolute inset-[9px] flex items-center justify-center rounded-full bg-white">
        <span class="text-sm font-extrabold" style="color: {{ $c }}">{{ $pct }}%</span>
    </div>
</div>
