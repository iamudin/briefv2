@props(['title', 'kicker' => null, 'back' => null, 'badge' => null, 'tone' => 'gold'])
@php
    $jab = \App\Support\Akses::jabatan();
    $badgeClass = match ($tone) {
        'green' => 'bg-green-100 text-green-800',
        'red' => 'bg-red-50 text-red-700',
        'navy' => 'bg-navy-700 text-white',
        default => 'bg-gold-500 text-navy-900',
    };
@endphp
<header {{ $attributes->class('bg-navy-900 text-white lg:mx-8 lg:mt-6 lg:rounded-2xl') }}>
    <div class="flex flex-col gap-3 px-5 pt-4 pb-5 lg:px-8 lg:py-6">
        <div class="flex items-center justify-between gap-3 lg:hidden">
            @if ($back)
                <a href="{{ $back }}" wire:navigate class="-ms-1 flex items-center gap-1 rounded-lg p-1 text-sm font-semibold text-navy-100" aria-label="Kembali">
                    <flux:icon name="chevron-left" class="size-5" /> Kembali
                </a>
            @else
                <div class="flex items-center gap-2.5">
                    <div class="flex size-9 items-center justify-center rounded-[10px] bg-white"><img src="/img/logo-brief.png" alt="Logo BRIEF" class="size-[30px] object-contain"></div>
                    <span class="text-lg font-extrabold tracking-[2px]">BRIEF</span>
                </div>
            @endif
            <div class="flex min-w-0 items-center gap-2">
                <span class="truncate rounded-full bg-navy-700 px-3 py-1.5 text-xs font-semibold">{{ $jab ? \Illuminate\Support\Str::limit($jab->nama, 26) : auth()->user()->role->label() }}</span>
                <button type="button" x-data @click="$store.nav.open = true" class="rounded-lg p-1 text-navy-100" aria-label="Buka menu"><flux:icon name="bars-3" class="size-6" /></button>
            </div>
        </div>
        @if ($back)
            <a href="{{ $back }}" wire:navigate class="hidden w-fit items-center gap-1 text-xs font-semibold text-navy-200 hover:text-white lg:flex"><flux:icon name="chevron-left" class="size-4" /> Kembali</a>
        @endif
        <div class="flex items-end justify-between gap-3">
            <div class="flex min-w-0 flex-col gap-0.5">
                @if ($kicker)<span class="text-xs text-navy-200">{{ $kicker }}</span>@endif
                <h1 class="text-[22px] font-bold leading-tight lg:text-[26px]">{{ $title }}</h1>
            </div>
            @if ($badge)
                <span class="shrink-0 rounded-full px-3 py-1.5 text-xs font-bold {{ $badgeClass }}">{{ $badge }}</span>
            @endif
            @isset($aksi){{ $aksi }}@endisset
        </div>
        {{ $slot }}
    </div>
</header>
