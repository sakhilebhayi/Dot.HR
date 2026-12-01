<button {{ $attributes->merge(['type' => 'button', 'class' => 'dot-btn dot-btn-danger-solid']) }}>
    {{ $slot }}
</button>
