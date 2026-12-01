@props(['id' => null, 'maxWidth' => null])
@php($id = $id ?? md5($attributes->wire('model')))

<x-modal :id="$id" :maxWidth="$maxWidth" {{ $attributes }}>
    <div class="rg-modal__body">
        <h2 id="{{ $id }}-title" class="rg-modal__title rg-bad-text">{{ $title }}</h2>
        <div class="rg-modal__content">{{ $content }}</div>
    </div>

    <div class="rg-modal__foot">
        {{ $footer }}
    </div>
</x-modal>
