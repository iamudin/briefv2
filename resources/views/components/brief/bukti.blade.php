@props(['buktis', 'ukuran' => 'size-16'])
{{-- Bukti laporan yang sudah diunggah: gambar tampil sebagai pratinjau, dokumen sebagai nama berkas. Ketuk untuk membuka. --}}
@if ($buktis->isNotEmpty())
    <div {{ $attributes->class('flex flex-wrap items-center gap-2') }}>
        @foreach ($buktis as $b)
            @if ($b->isGambar())
                <a href="{{ $b->url() }}" target="_blank" title="{{ $b->nama }}" data-bukti="{{ $b->id }}"
                   class="block shrink-0 overflow-hidden rounded-lg border border-line bg-surface hover:border-navy-300">
                    <img src="{{ $b->url() }}" class="{{ $ukuran }} object-cover" alt="Bukti {{ $b->nama }}" loading="lazy">
                </a>
            @else
                {{-- Dokumen: nama berkas terbaca (bukan ubin kecil yang terpotong) --}}
                <a href="{{ $b->url() }}" target="_blank" title="{{ $b->nama }}" data-bukti="{{ $b->id }}"
                   class="flex max-w-56 min-w-0 shrink-0 items-center gap-1.5 rounded-lg border border-line bg-surface px-2.5 py-2 text-xs font-semibold text-navy-900 hover:border-navy-300">
                    <flux:icon name="document-text" class="size-4 shrink-0 text-muted" />
                    <span class="truncate">{{ $b->nama }}</span>
                </a>
            @endif
        @endforeach
    </div>
@endif
