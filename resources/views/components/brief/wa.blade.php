@props(['pesan' => null, 'label' => null, 'ringkas' => false])
{{-- Status notifikasi WhatsApp: terkirim / antre / gagal / tidak dikirim (+ alasan) --}}
@if ($pesan)
    @php
        $c = match ($pesan->statusTone()) {
            'green' => 'bg-green-100 text-green-800', 'red' => 'bg-red-50 text-red-700', 'gold' => 'bg-gold-50 text-gold-800', default => 'bg-surface text-muted',
        };
        $judul = trim(($label ? $label.': ' : '').$pesan->statusLabel().' · '.$pesan->created_at->format('d/m H.i')
            .($pesan->terkirim_at ? ' (terkirim '.$pesan->terkirim_at->format('H.i').')' : '')
            .($pesan->galat ? ' — '.$pesan->galat : ''));
    @endphp
    <span {{ $attributes->class("b-chip $c") }} title="{{ $judul }}" data-wa-status="{{ $pesan->status }}">
        <svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm5.2 14.1c-.2.6-1.3 1.2-1.8 1.2-.5.1-1 .2-3.3-.7-2.8-1.1-4.5-3.9-4.7-4.1-.1-.2-1.1-1.5-1.1-2.9s.7-2 1-2.3c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.4 0 .5l-.3.5-.4.4c-.1.2-.3.3-.1.6.2.3.8 1.3 1.7 2.1 1.2 1 2.1 1.3 2.4 1.5.3.1.5.1.6-.1l.9-1c.2-.3.4-.2.6-.1l1.9.9c.3.1.5.2.5.3.1.2.1.7-.1 1.3Z"/></svg>
        @unless ($ringkas){{ $label ? $label.' · ' : '' }}{{ $pesan->statusLabel() }}@endunless
    </span>
    @if ($pesan->status !== 'terkirim' && $pesan->galat && ! $ringkas)
        <span class="block text-[10px] text-muted">{{ $pesan->galat }}</span>
    @endif
@endif
