<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Models\Employee;
use App\Models\InfoDotWork;
use App\Models\LifecycleChecklist;
use App\Models\Team;
use App\Models\User;
use App\Services\Hr\Lifecycle;
use App\Support\Hr\HrAccess;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Work contract 0.4.1 in Dot.HR: a process step in InfoDot starts an onboarding or offboarding checklist here.
 *
 * The order's kind says which. The step's assignee is the person joining or leaving, found by the employee record linked
 * to their InfoDot account in the business the pass names. The person who started the run in InfoDot must be an HR
 * administrator of that business here, the same rule as starting a checklist by hand; anyone else is refused and InfoDot
 * shows the refusal on the step.
 *
 * Starting a checklist that is already open for that person joins it, exactly as the button here does, so a step sent
 * twice, or a checklist HR already started by hand, never makes a second one. The step's source is unique on
 * infodot_work, which is what makes asking twice return what was made the first time.
 *
 * The step is finished when HR finishes the checklist here, and cancelled when HR cancels it.
 */
class HrWorkReceiver implements WorkReceiver
{
    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
        private Lifecycle $lifecycle,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        return LifecycleChecklist::withoutTeamScope(function () use ($order) {
            $existing = InfoDotWork::where('source', $order->source)->first();

            if ($existing !== null) {
                return self::receipt($existing);
            }

            if ($order->kind === null || ! array_key_exists($order->kind, LifecycleChecklist::PROCESSES)) {
                throw new WorkRefused(WorkRefused::KIND_UNKNOWN);
            }

            $team = Team::where('infodot_team_uuid', $order->companyUuid)->first();

            if ($team === null) {
                throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
            }

            $requester = $this->person($order->requestedBy);

            if ($requester === null || HrAccess::forTeamId($requester, $team->id)?->isAdmin() !== true) {
                throw new WorkRefused(WorkRefused::NOT_ALLOWED);
            }

            if ($order->assigneeUuid === null) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NEEDED);
            }

            $employee = Employee::where('team_id', $team->id)->where('infodot_user_uuid', $order->assigneeUuid)->first();

            if ($employee === null || $employee->status === 'terminated') {
                throw new WorkRefused(WorkRefused::NOT_ON_RECORD);
            }

            $checklist = $this->lifecycle->start($employee, $order->kind, $requester->id, ['due_on' => $order->dueOn]);

            try {
                $work = InfoDotWork::create([
                    'team_id' => $team->id,
                    'source' => $order->source,
                    'lifecycle_checklist_id' => $checklist->id,
                    'link' => $order->link,
                    'context' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
                ]);
            } catch (UniqueConstraintViolationException) {
                // The same step arrived twice at once: the other request linked it.
                $work = InfoDotWork::where('source', $order->source)->firstOrFail();
            }

            return self::receipt($work);
        });
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        return LifecycleChecklist::withoutTeamScope(function () use ($team, $sources) {
            $found = [];

            InfoDotWork::where('team_id', $team->id)->whereIn('source', $sources)->with('checklist.tasks')->get()
                ->each(function (InfoDotWork $work) use (&$found) {
                    $found[$work->source] = self::receipt($work);
                });

            return $found;
        });
    }

    /** Where the checklist behind a step stands, in the contract's words. */
    public static function receipt(InfoDotWork $work): WorkReceipt
    {
        return LifecycleChecklist::withoutTeamScope(function () use ($work) {
            $checklist = $work->checklist;

            if ($checklist === null) {
                return new WorkReceipt(ref: 'gone-'.$work->id, status: WorkReceipt::CANCELLED);
            }

            $status = match (true) {
                $checklist->status === 'done' => WorkReceipt::DONE,
                $checklist->status === 'cancelled' => WorkReceipt::CANCELLED,
                $checklist->tasks()->whereNotNull('completed_at')->exists() => WorkReceipt::STARTED,
                default => WorkReceipt::OPEN,
            };

            $doneBy = $status === WorkReceipt::DONE && $checklist->finished_by !== null
                ? User::whereKey($checklist->finished_by)->value('infodot_user_uuid')
                : null;

            return new WorkReceipt(
                ref: (string) $checklist->id,
                status: $status,
                url: route('lifecycle.show', $checklist),
                doneByUuid: is_string($doneBy) && $doneBy !== '' ? $doneBy : null,
                doneAt: $status === WorkReceipt::DONE ? $checklist->completed_at?->toIso8601String() : null,
            );
        });
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}
