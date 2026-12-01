<section {{ $attributes->merge(['class' => 'rg-settings']) }}>
    <x-section-title>
        <x-slot name="title">{{ $title }}</x-slot>
        <x-slot name="description">{{ $description }}</x-slot>
    </x-section-title>

    <div class="rg-settings__panel dot-card dot-card--pad">
        {{ $content }}
    </div>
</section>
