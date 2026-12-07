<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\RecheckCompanyMembership;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * What the shared sign-in package needs to know about HR's users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, two-factor settings, tokens, or an
 * employee, applicant or profile record: those carry user_id, so the user row is attached to, never recreated or deleted.
 * After sign-in it asks InfoDot to confirm the company memberships the person holds here, and with Dot Connect switched
 * on (R-81) it first joins the companies InfoDot lists for them, through the same sync the older sign-in uses. Employee linking by verified email (LinkEmployeesOnLogin) still runs because the package signs people
 * in through the session guard, which fires the Login event.
 */
class HrProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // EA-1 (T-01): company teams are not in the OIDC token, so InfoDot is asked directly whether this person is still a
        // member of each company team they hold here; one they have left is removed now, and roles follow InfoDot's. An
        // unclear answer changes nothing. The personal workspace exists from the first sign-in (made at creation).
        if ($user instanceof User) {
            try {
                $this->followInfoDotEmail($user, $claims);
            } catch (Throwable $e) {
                report($e); // EA-9 (NEW-6): a clash copying the address never fails the sign-in itself
            }

            // R-81: with Connect on, the companies InfoDot lists are joined now and the person opens in the business they
            // are working in. With Connect off this reads nothing. If InfoDot cannot be asked they land where they were,
            // and their first page asks again (and holds a company closed until InfoDot answers).
            try {
                app(FollowInfoDotContext::class)($user, atSignIn: true);
                $user->unsetRelation('currentTeam');
            } catch (ConnectUnavailable $e) {
                Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
            } catch (Throwable $e) {
                report($e); // never stands between a person and signing in
            }

            try {
                app(RecheckCompanyMembership::class)($user);
            } catch (Throwable $e) {
                report($e); // never stands between a person and signing in
            }
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if ($user instanceof User) {
            Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
        }
    }

    /**
     * EA-1 (S-01): the email of an InfoDot-linked account follows InfoDot's verified address (the package only signs in with
     * `email_verified: true`), so the address employee linking trusts is always the one InfoDot proved. Skipped when another
     * local account already holds that address (it is left for the claim flow and logged).
     *
     * @param  array<string, mixed>  $claims
     */
    private function followInfoDotEmail(User $user, array $claims): void
    {
        $email = mb_strtolower(trim((string) ($claims['email'] ?? '')));

        if ($email === '' || ! filled($user->infodot_user_uuid) || ! hash_equals((string) $user->infodot_user_uuid, (string) ($claims['sub'] ?? ''))) {
            return;
        }

        if ($email === mb_strtolower((string) $user->email)) {
            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            return;
        }

        if (User::query()->whereRaw('lower(email) = ?', [$email])->whereKeyNot($user->getKey())->exists()) {
            Log::warning('InfoDot email not copied: another local account holds that address.', ['user_id' => $user->id]);

            return;
        }

        // Two saves: User's saving hook drops the verification of any changed address, then InfoDot's proof sets it again.
        $user->forceFill(['email' => $email])->save();
        $user->forceFill(['email_verified_at' => now()])->save();
    }
}
