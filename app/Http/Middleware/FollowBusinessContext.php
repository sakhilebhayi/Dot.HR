<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies, roles and access follow InfoDot within about a minute, instead of
 * only at sign-in.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on, someone is signed in and their account is linked to InfoDot. It sits
 * in the web group after the audit context and before the company check (EnsureCompanyEntitled), so Livewire's
 * endpoints are covered too. When following InfoDot closes the company the request was made in, the request stops
 * with the answer the company check gives a removed member: nothing behind it runs as another workspace.
 *
 * When InfoDot cannot be reached, its last answer is used for fifteen minutes. After that a company's records are not
 * opened until InfoDot answers again (R-81 decision 4: Dot.HR fails closed). Nothing is deleted or changed, and the
 * person is not signed out. What stays reachable: everything a signed-out person can reach, signing out, switching
 * workspace, the person's own account page and their own data routes (EnsureCompanyEntitled's ways out), and the
 * personal workspace or a team InfoDot does not know, because no company's membership decides who may open those.
 * A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    /** Reachable while a company is held closed, on top of EnsureCompanyEntitled's ways out: the person's own account. */
    private const ALWAYS = ['profile.show'];

    public function __construct(private FollowInfoDotContext $follow, private EnsureCompanyEntitled $companies) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! Connect::enabled() || ! $user instanceof User || blank($user->infodot_user_uuid)) {
            return $next($request);
        }

        $workingIn = $user->current_team_id;

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            return $this->unknown($request, $next, $user, $e);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        if ($outcome !== FollowInfoDotContext::APPLIED) {
            return $next($request);
        }

        $user->unsetRelation('currentTeam');

        // The company they were working in has just closed to them: the membership re-check has moved them to their
        // own workspace, and this request, made for that company, goes no further.
        if ($workingIn !== null && (int) $user->current_team_id !== (int) $workingIn && $this->companies->guarded($request)) {
            return $this->companies->removed($request);
        }

        return $next($request);
    }

    private function unknown(Request $request, Closure $next, User $user, ConnectUnavailable $e): Response
    {
        // A missing setting on this server is ours to fix and says nothing about the person: carry on as before Connect.
        if ($e->reason === 'not_configured') {
            Log::warning('Dot Connect is on but not configured; the business context is not being followed.');

            return $next($request);
        }

        $team = $request->routeIs(...self::ALWAYS) || ! $this->companies->guarded($request) ? null : $user->currentTeam;

        if (! $team instanceof Team || ! $team->isInfoDotCompany()) {
            return $next($request);
        }

        Log::warning('Dot Connect: no recent answer from InfoDot; a company is held closed.', ['reason' => $e->reason, 'team_id' => $team->id]);

        $message = 'Dot.HR cannot confirm your access to '.$team->name.' right now, so its records are closed for the moment. Nothing has been deleted or changed. Please try again in a minute.';

        // Livewire discards a non-redirect response from a persistent middleware, so its updates get a real error status too.
        if ($request->expectsJson() || $request->headers->has('X-Livewire') || $request->is('livewire/*', 'livewire-*/update')) {
            return response()->json(['message' => $message, 'reason' => 'access_unconfirmed'], 503)
                ->header('Retry-After', '60')->header('Cache-Control', 'no-store, private');
        }

        return response()->view('errors.platform-unavailable', [
            'title' => 'Dot.HR cannot confirm your access right now',
            'message' => $message,
            'signedIn' => true,
            // The workspaces that do not wait for InfoDot, by name only.
            'workspaces' => $user->allTeams()->reject(fn (Team $other) => $other->isInfoDotCompany())->values(),
        ], 503)->header('Cache-Control', 'no-store, private')->header('Retry-After', '60');
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->headers->has('X-Livewire')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
