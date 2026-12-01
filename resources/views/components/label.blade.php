@props(['value'])

<label {{ $attributes->merge(['class' => 'rg-field-label']) }}>
    {{ $value ?? $slot }}
</label>
