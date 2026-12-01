<?php

namespace App\Services\Notify;

use App\Models\Application;
use App\Models\Team;
use App\Models\User;
use App\Notifications\CandidateUpdateNotification;
use App\Notifications\LifecycleNotification;
use App\Notifications\NewApplicationNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;

/**
 * Every in-app notice Dot.HR writes is also offered to Dot.Notify as an email (R-32 follow-up,
 * 2026-11-01). Listening to "a database notice was written" covers every place that tells
 * someone something, without touching each one; leave notices are left out because the leave
 * observer already sends its own, richer events.
 *
 * What goes out is the minimum: who the business is, what kind of thing happened, and a link back
 * into Dot.HR. The notice's text stays in Dot.HR. Delivery is queued, never throws and never
 * slows the request (NotifyClient), and with Notify not configured nothing is sent at all.
 * Whether an email is actually sent is decided in Notify: the business turns each event on there.
 */
final class ForwardNoticesToNotify
{
    public function __construct(private NotifyClient $notify) {}

    public function handle(NotificationSent $event): void
    {
        if ($event->channel !== 'database' || ! $event->notifiable instanceof User || ! $this->notify->enabled()) {
            return;
        }

        try {
            $this->forward($event->notification, $event->notifiable, (string) $event->notification->id);
        } catch (Throwable) {
            // An email that cannot be prepared must never affect the notice itself.
        }
    }

    /**
     * EA-3 (E-06): an email sits in inboxes (and on lock screens) where others may read it, so a notice about a grievance or
     * disciplinary case, an improvement plan or someone leaving travels with a neutral title; the details stay behind the
     * sign-in at the link. Other notices keep their own title.
     */
    public static function emailTitle(string $title, ?string $url): string
    {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);

        return preg_match('#/(cases|plans|leaving)(/|$)|/my-work/(cases|plans|exit-interview|resignation|certificates)#', $path) === 1
            ? 'You have an update in Dot.HR'
            : $title;
    }

    /**
     * EA-5 (E-08): notices a person may choose not to be emailed about (training, learning, feedback, shift swaps,
     * certification reminders). Everything about their employment itself is always sent.
     */
    public static function isOptional(?string $url): bool
    {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        $fragment = (string) parse_url((string) $url, PHP_URL_FRAGMENT);

        return $fragment === 'certifications'
            || preg_match('#^/(my-work/)?(learning|training|feedback|competencies|certifications)(/|$)|^/(my-work/)?(schedule/)?swaps(/|$)#', $path) === 1;
    }

    private function forward(object $notice, User $recipient, string $id): void
    {
        if ($id === '') {
            return;
        }

        if ($notice instanceof NewApplicationNotification) {
            $application = $notice->application;
            if ($team = Team::query()->find($application->team_id)) {
                $this->notify->notice('application.received', $team, $recipient, [
                    'role_title' => $notice->roleTitle,
                    'reference' => $application->reference(),
                    'url' => NotifyClient::https(route('hiring.applications.show', $application->id)),
                ], $id);
            }

            return;
        }

        if ($notice instanceof CandidateUpdateNotification) {
            $application = Application::withoutTeamScope(fn () => Application::query()->with('vacancy')->find($notice->applicationId));
            if ($application && ($team = Team::query()->find($application->team_id))) {
                $this->notify->notice('application.updated', $team, $recipient, [
                    'business_name' => (string) $team->name,
                    'role_title' => (string) ($application->vacancy->title ?? ''),
                    'update' => $notice->title,
                    'url' => NotifyClient::https(route('me.applications.show', $application->id)),
                ], $id);
            }

            return;
        }

        if ($notice instanceof LifecycleNotification && ! $recipient->email_optional_updates && self::isOptional($notice->url)) {
            return; // EA-5 (E-08): the person turned optional emails off; the notice is still under their bell.
        }

        if ($notice instanceof LifecycleNotification && $notice->teamId !== null && ($team = Team::query()->find($notice->teamId))) {
            $this->notify->notice('hr.update', $team, $recipient, [
                'business_name' => (string) $team->name,
                'title' => self::emailTitle($notice->title, $notice->url),
                'url' => NotifyClient::https($notice->url ?? route('my-work.index')),
            ], $id);
        }
    }
}
