@props(['show' => 'false', 'judul' => null, 'lebar' => 'lg:max-w-lg'])
{{-- Bottom-sheet di HP, dialog tengah di desktop. $show = ekspresi Livewire/Alpine boolean (entangle). --}}
<div x-data="{ open: @entangle($show).live }" x-cloak x-show="open" class="fixed inset-0 z-[60] flex items-end justify-center lg:items-center" role="dialog" aria-modal="true">
    <div x-show="open" x-transition.opacity class="absolute inset-0 bg-navy-950/60" @click="open = false"></div>
    <div x-show="open" x-transition class="relative max-h-[92vh] w-full overflow-y-auto rounded-t-3xl bg-white p-5 pb-8 shadow-xl lg:rounded-3xl lg:pb-5 {{ $lebar }}">
        <div class="mx-auto mb-3 h-1.5 w-10 rounded-full bg-line lg:hidden"></div>
        @if ($judul)<h2 class="mb-3 text-base font-bold">{{ $judul }}</h2>@endif
        {{ $slot }}
    </div>
</div>
