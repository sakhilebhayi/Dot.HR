<button {{ $attributes->merge(['type' => 'button', 'class' => 'dot-btn']) }}>
    {{ $slot }}
</button>
