@props(['sumber'])
@php
    $map = ['rutin' => ['Tupoksi', 'bg-green-100 text-green-800'], 'atasan' => ['Dari atasan', 'bg-navy-100 text-navy-900'],
        'prioritas' => ['Prioritas', 'bg-red-50 text-red-700'], 'inisiatif' => ['Inisiatif', 'bg-gold-50 text-gold-800']];
    [$l, $c] = $map[$sumber] ?? [$sumber, 'bg-surface text-muted'];
@endphp
<span {{ $attributes->class("b-chip $c") }}>{{ $l }}</span>
