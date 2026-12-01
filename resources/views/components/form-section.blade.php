@props(['submit'])

<section {{ $attributes->merge(['class' => 'rg-settings']) }}>
    <x-section-title>
        <x-slot name="title">{{ $title }}</x-slot>
        <x-slot name="description">{{ $description }}</x-slot>
    </x-section-title>

    <form wire:submit="{{ $submit }}" class="rg-settings__panel dot-card dot-card--pad">
        <div class="rg-settings__fields">
            {{ $form }}
        </div>

        @if (isset($actions))
            <div class="rg-settings__actions">
                {{ $actions }}
            </div>
        @endif
    </form>
</section>
