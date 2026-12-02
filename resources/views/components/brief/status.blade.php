@props(['tone' => 'gray'])
@php
    $c = match ($tone) {
        'green' => 'bg-green-100 text-green-800', 'gold' => 'bg-gold-50 text-gold-800', 'red' => 'bg-red-50 text-red-700',
        'navy' => 'bg-navy-100 text-navy-900', default => 'bg-surface text-muted',
    };
@endphp
<span {{ $attributes->class("b-chip $c") }}>{{ $slot }}</span>
