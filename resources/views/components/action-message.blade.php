@props(['on'])

<div x-data="{ shown: false, timeout: null }"
    x-init="@this.on('{{ $on }}', () => { clearTimeout(timeout); shown = true; timeout = setTimeout(() => { shown = false }, 2000); })"
    x-show="shown"
    style="display: none;"
    role="status"
    {{ $attributes->merge(['class' => 'dot-note']) }}>
    {{ $slot->isEmpty() ? 'Saved.' : $slot }}
</div>
