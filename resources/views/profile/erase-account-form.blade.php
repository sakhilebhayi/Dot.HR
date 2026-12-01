<x-action-section>
    <x-slot name="title">{{ __('Erase my Dot.HR account') }}</x-slot>

    <x-slot name="description">{{ __('Remove your account, career profile and job applications from Dot.HR.') }}</x-slot>

    <x-slot name="content">
        <div class="max-w-xl text-sm text-gray-600 dark:text-gray-400">
            <p>{{ __('This erases your name, email address, career profile, job applications and sign-ins here. It cannot be undone.') }}</p>
            <p class="mt-2">{{ __('Employment records an employer must keep by law (leave, pay inputs, documents) are not erased: they are unlinked from you and removed when the employer\'s retention period ends. Your InfoDot account is separate.') }}</p>
        </div>

        <form method="POST" action="{{ route('account.erase') }}" class="mt-5">
            @csrf
            <label for="confirm_email" class="block text-sm font-medium">{{ __('Type your email address to confirm') }}</label>
            <input id="confirm_email" name="confirm_email" type="email" autocomplete="off" required class="dot-input mt-1 block w-full max-w-xl" aria-describedby="erase-error">
            @error('confirm_email', 'eraseAccount')
                <p id="erase-error" class="mt-2 text-sm text-red-600" role="alert">{{ $message }}</p>
            @enderror
            <x-danger-button type="submit" class="mt-4">{{ __('Erase my account') }}</x-danger-button>
        </form>
    </x-slot>
</x-action-section>
