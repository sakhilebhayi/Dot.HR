<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Hr\HrAccess;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;

/**
 * Jetstream's HasTeams trait declares its relations without generics; these narrow them to this app's Team model.
 *
 * @property-read Team|null $currentTeam
 * @property-read Collection<int, Team> $ownedTeams
 * @property-read Collection<int, Team> $teams
 *
 * @method \Illuminate\Database\Eloquent\Relations\BelongsTo<Team, $this> currentTeam()
 * @method \Illuminate\Database\Eloquent\Relations\HasMany<Team, $this> ownedTeams()
 * @method \Illuminate\Database\Eloquent\Relations\BelongsToMany<Team, $this> teams()
 * @method \Illuminate\Support\Collection<int, Team> allTeams()
 * @method Team|null personalTeam()
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasProfilePhoto;
    use HasTeams;
    use Notifiable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * EA-1 (S-01): an email address is only ever "verified" for the address that was verified. Whatever changes it (a form,
     * an import, a console fix), the verification goes with it unless the same save sets it again, so employee linking
     * (LinkEmployeesByEmail) and InfoDot's verified-email matching never trust an address nobody proved.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->exists && $user->isDirty('email') && ! $user->isDirty('email_verified_at')
                && mb_strtolower((string) $user->email) !== mb_strtolower((string) $user->getOriginal('email'))) {
                $user->email_verified_at = null;
            }
        });

        // R-81: employee records linked to this account carry its InfoDot person reference, so they follow when the
        // account is linked to InfoDot (first central sign-in, a claim) or the link is dropped (erasure). Written
        // straight to the column: it is a derived value, so no employee event fires and nothing is added to the audit log.
        static::saved(function (User $user) {
            if ($user->wasChanged('infodot_user_uuid')) {
                DB::table('employees')->where('user_id', $user->id)->update(['infodot_user_uuid' => $user->infodot_user_uuid]);
            }
        });
    }

    /**
     * EA-6 (U-02): initials drawn here, as an inline SVG in the Register's accent, instead of Jetstream's third-party
     * avatar service (which the app's own CSP blocks, and which would send every member's name to another host).
     */
    protected function defaultProfilePhotoUrl(): string
    {
        $initials = collect(preg_split('/\s+/', trim((string) $this->name)) ?: [])
            ->filter()->take(2)->map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#e9f2f0"/>'
            .'<text x="32" y="32" dy=".35em" text-anchor="middle" font-family="Roboto, Arial, sans-serif" font-size="26" font-weight="500" fill="#114b45">'
            .e($initials !== '' ? $initials : '?').'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** @var array<int, Employee|null> */
    private array $hrEmployeeCache = [];

    /**
     * The employee record linked to this account in $team, if any (cached per instance).
     * Soft-deleted employees do not count. Looked up under the explicit team-scope opt-out
     * because it is already keyed by team and user.
     */
    public function hrEmployee(Team $team): ?Employee
    {
        if (! array_key_exists($team->id, $this->hrEmployeeCache)) {
            $this->hrEmployeeCache[$team->id] = Employee::withoutTeamScope(
                fn () => Employee::where('team_id', $team->id)->where('user_id', $this->id)->first()
            );
        }

        return $this->hrEmployeeCache[$team->id];
    }

    public function forgetHrEmployee(): void
    {
        $this->hrEmployeeCache = [];
    }

    /**
     * The person's own professional identity (R-32 Phase 3), if they have opened it.
     *
     * @return HasOne<ProfessionalProfile, $this>
     */
    public function professionalProfile(): HasOne
    {
        return $this->hasOne(ProfessionalProfile::class);
    }

    /**
     * Teams in which this person holds an HR grant or the admin role — the companies
     * whose recruiters can be "an employer" for profile visibility.
     *
     * @return list<int>
     */
    public function recruitingTeamIds(): array
    {
        $ids = [];

        foreach ($this->allTeams() as $team) {
            $access = HrAccess::forTeamId($this, $team->id);

            if ($access?->canRecruit()) {
                $ids[] = $team->id;
            }
        }

        return $ids;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * The account that holds this address, compared letter for letter. MariaDB's own comparison calls "jose@" and "josé@" the same, and an
     * account must never be given to someone else.
     */
    public static function whoHasTheAddress(string $email): ?self
    {
        $email = mb_strtolower(trim($email));

        return self::query()->whereRaw('lower(email) = ?', [$email])->get()->first(fn (self $user): bool => mb_strtolower($user->email) === $email);
    }
}
