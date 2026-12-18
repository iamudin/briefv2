@props(['buktis', 'ukuran' => 'size-16'])
{{-- Bukti laporan: gambar tampil sebagai pratinjau, dokumen sebagai nama berkas. Ketuk untuk membuka (pratinjau), ikon unduh untuk menyimpan.
     Berkas privat: dibuka lewat rute yang memeriksa hak akses, bukan URL publik. --}}
@if ($buktis->isNotEmpty())
    <div {{ $attributes->class('flex flex-wrap items-center gap-2') }}>
        @foreach ($buktis as $b)
            @if ($b->isGambar())
                <div class="relative shrink-0">
                    <a href="{{ $b->url() }}" target="_blank" title="{{ $b->nama }}" data-bukti="{{ $b->id }}"
                       class="block overflow-hidden rounded-lg border border-line bg-surface hover:border-navy-300">
                        <img src="{{ $b->url() }}" class="{{ $ukuran }} object-cover" alt="Bukti {{ $b->nama }}" loading="lazy">
                    </a>
                    <a href="{{ $b->urlUnduh() }}" title="Unduh {{ $b->nama }}" aria-label="Unduh {{ $b->nama }}" data-unduh-bukti="{{ $b->id }}"
                       class="absolute right-0.5 bottom-0.5 flex size-5 items-center justify-center rounded bg-white/90 text-navy-900 shadow-sm hover:bg-white">
                        <flux:icon name="arrow-down-tray" class="size-3" />
                    </a>
                </div>
            @else
                {{-- Dokumen: nama berkas terbaca (bukan ubin kecil yang terpotong) --}}
                <div class="flex max-w-60 min-w-0 shrink-0 items-center rounded-lg border border-line bg-surface text-xs font-semibold text-navy-900 hover:border-navy-300">
                    <a href="{{ $b->url() }}" target="_blank" title="{{ $b->nama }}" data-bukti="{{ $b->id }}" class="flex min-w-0 items-center gap-1.5 py-2 pr-1 pl-2.5">
                        <flux:icon name="document-text" class="size-4 shrink-0 text-muted" />
                        <span class="truncate">{{ $b->nama }}</span>
                    </a>
                    <a href="{{ $b->urlUnduh() }}" title="Unduh {{ $b->nama }}" aria-label="Unduh {{ $b->nama }}" data-unduh-bukti="{{ $b->id }}"
                       class="flex shrink-0 items-center self-stretch border-l border-line px-2 text-muted hover:text-navy-900">
                        <flux:icon name="arrow-down-tray" class="size-3.5" />
                    </a>
                </div>
            @endif
        @endforeach
    </div>
@endif
