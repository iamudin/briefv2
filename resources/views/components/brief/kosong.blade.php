@props(['icon' => 'inbox', 'judul' => 'Belum ada data'])
<div {{ $attributes->class('flex flex-col items-center gap-2 rounded-2xl border border-dashed border-line-strong bg-white px-6 py-8 text-center') }}>
    <flux:icon :name="$icon" class="size-8 text-navy-300" />
    <div class="text-sm font-bold text-ink">{{ $judul }}</div>
    <div class="max-w-sm text-xs text-muted">{{ $slot }}</div>
</div>
