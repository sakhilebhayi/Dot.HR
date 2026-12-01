@props(['for'])

@error($for)
    <p {{ $attributes->merge(['class' => 'rg-field-error']) }} role="alert">{{ $message }}</p>
@enderror
