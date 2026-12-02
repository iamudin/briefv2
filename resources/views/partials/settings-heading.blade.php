{{-- Header halaman akun (Profil / Keamanan) bergaya BRIEF --}}
<x-brief.hero kicker="Akun saya" title="Profil & Keamanan">
    <div class="grid grid-cols-2 gap-1 rounded-xl bg-navy-700 p-1 lg:max-w-sm" role="tablist">
        @foreach (['profile.edit' => 'Profil', 'security.edit' => 'Keamanan'] as $r => $l)
            <a href="{{ route($r) }}" wire:navigate role="tab" aria-selected="{{ request()->routeIs($r) ? 'true' : 'false' }}"
               @class(['rounded-lg px-2 py-2 text-center text-xs font-bold transition lg:text-sm', 'bg-white text-navy-900' => request()->routeIs($r), 'text-navy-200 hover:text-white' => ! request()->routeIs($r)])>{{ $l }}</a>
        @endforeach
    </div>
</x-brief.hero>
