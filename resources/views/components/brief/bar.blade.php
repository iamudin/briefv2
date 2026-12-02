@props(['pct' => 0, 'color' => 'bg-green-600', 'h' => 'h-2'])
<div {{ $attributes->class("$h overflow-hidden rounded-full bg-line") }}>
    <div class="{{ $h }} {{ $color }} rounded-full transition-all" style="width: {{ max(0, min(100, $pct)) }}%"></div>
</div>
