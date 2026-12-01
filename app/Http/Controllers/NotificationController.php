<?php

namespace App\Http\Controllers;

use App\Livewire\NotificationBell;
use App\Services\Notify\ForwardNoticesToNotify;
use App\Services\Notify\NotifyClient;
use App\Support\Hr\HrAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * EA-5 (E-02, E-04, E-08): every notice a person has, newest first and paged (the bell shows the latest ten), opening one
 * marks it read and goes to what it is about; the person's choice about optional emails; and, for HR administrators,
 * whether this business's HR emails are switched on at all.
 */
class NotificationController extends Controller
{
    public function index(Request $request, NotifyClient $notify): View
    {
        $user = $request->user();
        $access = HrAccess::current($user);
        $team = $access?->team();

        return view('notifications.index', [
            'notifications' => $user->notifications()->latest()->paginate(20),
            'unread' => $user->unreadNotifications()->count(),
            'optionalEmail' => (bool) $user->email_optional_updates,
            // Email for HR events goes through Dot.Notify; an administrator sees plainly whether it can.
            'emailStatus' => $access?->isAdmin() ? match (true) {
                ! $notify->enabled() => 'off: Dot.HR is not connected to Dot.Notify yet',
                $team === null || blank($team->infodot_team_uuid) => 'off for this workspace: it is not an InfoDot company',
                default => 'on: sent through Dot.Notify for the events your business has switched on there',
            } : null,
        ]);
    }

    public function open(Request $request, string $notification): RedirectResponse
    {
        $row = $request->user()->notifications()->whereKey($notification)->firstOrFail();
        $row->markAsRead();

        return redirect()->to(NotificationBell::safeUrl($row->data['url'] ?? null) ?? route('notifications.index'));
    }

    public function readAll(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('status', 'All notifications marked read.');
    }

    public function preferences(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['email_optional_updates' => $request->boolean('email_optional_updates')])->save();

        return back()->with('status', 'Saved. Notices about your employment always reach you; this only covers optional updates.');
    }

    /** For the page: is this notice one a person may switch off? */
    public static function optional(?string $url): bool
    {
        return ForwardNoticesToNotify::isOptional($url);
    }
}
