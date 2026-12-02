{{-- Kartu konten halaman akun --}}
<x-brief.page class="lg:max-w-3xl">
    {{ $atas ?? '' }}
    <section class="b-card flex flex-col gap-1">
        @if ($heading ?? null)<h2 class="b-h2">{{ $heading }}</h2>@endif
        @if ($subheading ?? null)<p class="b-sub">{{ $subheading }}</p>@endif
        <div class="mt-2 w-full">
            {{ $slot }}
        </div>
    </section>
    {{ $bawah ?? '' }}
</x-brief.page>
