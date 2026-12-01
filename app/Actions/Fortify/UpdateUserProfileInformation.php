<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'photo' => ['nullable', 'mimes:jpg,jpeg,png', 'max:1024'],
        ])->validateWithBag('updateProfileInformation');

        // EA-1 (S-01): a person's email address is their identity here: employee records link to it and InfoDot matches on
        // it. When identity comes from InfoDot (an InfoDot-linked account, or SSO enforced), it is changed in InfoDot only.
        if (self::emailLocked($user) && mb_strtolower(trim((string) $input['email'])) !== mb_strtolower((string) $user->email)) {
            throw ValidationException::withMessages([
                'email' => [__('Your email address comes from InfoDot. Change it in InfoDot and it follows here at your next sign-in.')],
            ])->errorBag('updateProfileInformation');
        }

        if (isset($input['photo'])) {
            $user->updateProfilePhoto($input['photo']);
        }

        if ($input['email'] !== $user->email &&
            $user instanceof MustVerifyEmail) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
            ])->save();
        }
    }

    /**
     * Update the given verified user's profile information.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            'email_verified_at' => null,
        ])->save();

        $user->sendEmailVerificationNotification();
    }

    /** Whether this account's email is owned by InfoDot (EA-1). */
    public static function emailLocked(User $user): bool
    {
        return filled($user->infodot_user_uuid) || (bool) config('dotsso.enabled');
    }
}
