<x-app-layout>
    <x-slot name="title">Your profile</x-slot>
    <div class="page-pad" style="max-width:980px;">
        <h1>Your profile</h1>
        <p class="rg-sub">
            @if (\App\Actions\Fortify\UpdateUserProfileInformation::emailLocked(auth()->user()))
                Your name as Dot.HR shows it, where you are signed in, and your account. Your email address and password live in InfoDot.
            @else
                Your name, email address, password and where you are signed in.
            @endif
        </p>
        <div>
            @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                @livewire('profile.update-profile-information-form')

                <x-section-border />
            @endif

            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.update-password-form')
                </div>

                <x-section-border />
            @endif

            @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.two-factor-authentication-form')
                </div>

                <x-section-border />
            @endif

            <div class="mt-10 sm:mt-0">
                @livewire('profile.logout-other-browser-sessions-form')
            </div>

            @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                <x-section-border />

                <div class="mt-10 sm:mt-0">
                    @livewire('profile.delete-user-form')
                </div>
            @else
                {{-- EA-3 (D-04): people who sign in through InfoDot have no password here, so erasure is confirmed by email. --}}
                <x-section-border />

                <div class="mt-10 sm:mt-0">
                    @include('profile.erase-account-form')
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
