@props(['tabs' => [], 'active' => null, 'model' => 'tab'])
{{-- Tab bergaya segmen di dalam hero (latar navy) --}}
<div role="tablist" class="grid gap-1 rounded-xl bg-navy-700 p-1" style="grid-template-columns: repeat({{ count($tabs) }}, minmax(0, 1fr));">
    @foreach ($tabs as $key => $label)
        <button type="button" role="tab" aria-selected="{{ $active === $key ? 'true' : 'false' }}" wire:click="$set('{{ $model }}', '{{ $key }}')"
            @class(['rounded-lg px-2 py-2 text-xs font-bold transition lg:text-sm', 'bg-white text-navy-900' => $active === $key, 'text-navy-200 hover:text-white' => $active !== $key])>
            {{ $label }}
        </button>
    @endforeach
</div>
