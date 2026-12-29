<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Actions\Hr\DecideLeaveRequest;
use App\Actions\Hr\LeaveStateException;
use App\Actions\Hr\LinkEmployeesByEmail;
use App\Actions\Hr\LinkEmployeeToUser;
use App\Http\Controllers\ContractorController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\Me\ProfessionalProfileController;
use App\Http\Controllers\PayrollController;
use App\Models\Application;
use App\Models\Employee;
use App\Models\Engagement;
use App\Models\EngagementMilestone;
use App\Models\ImprovementPlan;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\Team;
use App\Models\Timesheet;
use App\Models\User;
use App\Models\Vacancy;
use App\Services\Hr\Engagements;
use App\Services\Hr\ImprovementPlans;
use App\Services\Hr\Leaving;
use App\Services\Hr\Workforce;
use App\Services\Recruitment\HireFromOffer;
use App\Support\Hr\LocalTime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $team = Team::findOrFail($id['team']);
    $owner = User::findOrFail($team->user_id);
    Auth::setUser($owner);
    $ask = function (array $data, ?User $as = null) use ($owner): Request {
        $request = Request::create('/race', 'POST', $data);
        $request->setUserResolver(fn () => $as ?? $owner);
        app()->instance('request', $request);

        return $request;
    };
    $sync = fn (User $user, array $teams) => app(SyncTeamsFromInfoDot::class)($user, ['teams' => $teams, 'current_team_uuid' => $teams[0]['uuid'] ?? null]);
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $employee = isset($id['employee']) ? Employee::findOrFail($id['employee']) : null;
    $row = match ($argv[1]) {
        'leave' => LeaveRequest::findOrFail($id['requests'][$n]),
        'milestone' => EngagementMilestone::findOrFail($id['milestone']),
        'plan' => ImprovementPlan::findOrFail($id['plan']),
        'invoice' => Engagement::findOrFail($id['engagement']),
        'hire' => Offer::withoutTeamScope(fn () => Offer::findOrFail($id['offers'][$n])),
        'week' => Timesheet::findOrFail($id['sheet']),
        'link' => Employee::findOrFail($id['employees'][$n]),
        default => null,
    };
    $run = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create("new{$id['team']}@example.test", 'New Person', $id['uuid']),
        'company' => fn () => $sync(User::findOrFail($id['people'][$n]), [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin', 'entitled' => true]]),
        'employee' => fn () => app(EmployeeController::class)->store($ask(['first_name' => 'Thandi', 'last_name' => 'Race', 'email' => "thandi{$id['team']}@example.test", 'employment_type' => 'full_time', 'status' => 'active']), app(LinkEmployeesByEmail::class)),
        'link' => fn () => app(LinkEmployeeToUser::class)($row, User::findOrFail($id['user'])),
        'resign' => fn () => app(Leaving::class)->resign($employee, $owner, Carbon::parse(LocalTime::today())->addMonths(2), null, null),
        'submit' => fn () => app(Workforce::class)->submit($employee, Carbon::parse($id['week'])),
        'week' => fn () => $n % 2
            ? app(Workforce::class)->decide($row, true, null, $owner->id)
            : app(Workforce::class)->record($employee, ['clock_in_at' => $id['week'].' '.sprintf('%02d:00', 8 + $n), 'clock_out_at' => $id['week'].' '.sprintf('%02d:00', 9 + $n)], $owner->id),
        'leave' => fn () => app(DecideLeaveRequest::class)($owner, $row, 'approved'),
        'hire' => fn () => app(HireFromOffer::class)->accept($row, User::findOrFail($id['user'])),
        'milestone' => fn () => app(Engagements::class)->decide($row, $n % 2 === 0, null, $owner->id),
        'invoice' => fn () => app(ContractorController::class)->addInvoice($ask(['reference' => 'INV-1', 'amount' => 100, 'received_on' => now()->toDateString()]), $row),
        'plan' => fn () => $n % 2 ? app(ImprovementPlans::class)->cancel($row, 'Not needed', $owner) : app(ImprovementPlans::class)->complete($row, 'met', 'Done well', $owner),
        'skill' => fn () => app(ProfessionalProfileController::class)->addSkill($ask(['name' => 'Welding'])),
        'payroll' => fn () => app(PayrollController::class)->signOff($ask(['from' => $id['from'], 'to' => $id['to']])),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $run();
        echo 'fine';
    } catch (ValidationException|HttpException|LeaveStateException) {
        echo 'refused';
    } catch (RuntimeException $e) {
        // A plain sentence is an answer; a database error is not.
        $e::class === RuntimeException::class ? print ('refused') : throw $e;
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'null', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$uuid = fn (): string => (string) str()->uuid();
$audits = fn (string $action, int $row): int => DB::table('hr_audit_log')->where('action', $action)->where('subject_id', $row)->count();

for ($round = 1; $round <= 3; $round++) {
    $owner = User::factory()->create(['email' => 'race-'.$uuid().'@example.test']);
    $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Race', 'personal_team' => false, 'infodot_team_uuid' => $uuid()]);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    Auth::setUser($owner->fresh());
    $ids = ['team' => $team->id];
    $record = fn (string $kind = 'full_time'): Employee => Employee::factory()->create(['email' => 'race-'.$uuid().'@example.test', 'team_id' => $team->id, 'position_id' => null, 'employment_type' => $kind]);

    $said = six('person', $ids + ['uuid' => $uuid()]);
    $found = DB::table('users')->where('email', "new{$team->id}@example.test")->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $people = array_map(fn () => User::factory()->create(['email' => 'race-'.$uuid().'@example.test'])->id, range(0, 5));
    $said = six('company', $ids + ['people' => $people, 'uuid' => $new = $uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $made[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);

    $said = six('employee', $ids);
    $found = DB::table('employees')->where('team_id', $team->id)->where('last_name', 'Race')->count();
    $say('one new employee saved six times', $round, $found === 1, $said, "{$found} record", 1);

    $member = User::factory()->create(['email' => 'race-'.$uuid().'@example.test']);
    $team->users()->attach($member, ['role' => 'employee']);
    $said = six('link', $ids + ['user' => $member->id, 'employees' => array_map(fn () => $record()->id, range(0, 5))]);
    $found = DB::table('employees')->where('user_id', $member->id)->count();
    $say('one account linked to six records', $round, $found === 1, $said, "{$found} link", 1);

    $who = $record();
    $said = six('resign', $ids + ['employee' => $who->id]);
    $found = DB::table('resignations')->where('employee_id', $who->id)->count();
    $say('one resignation given six times', $round, $found === 1, $said, "{$found} resignation", 1);

    $who = $record();
    $week = Carbon::parse(LocalTime::today())->subWeeks(2)->startOfWeek();
    $said = six('submit', $ids + ['employee' => $who->id, 'week' => $week->toDateString()]);
    $sheets = DB::table('timesheets')->where('employee_id', $who->id)->get();
    $say('one week handed in six times', $round, $sheets->count() === 1, $said, $sheets->count().' timesheet', 1);

    if ($sheets->count() > 0) {
        $said = six('week', $ids + ['employee' => $who->id, 'week' => $week->toDateString(), 'sheet' => $sheets[0]->id]);
        $approved = (int) DB::table('timesheets')->where('id', $sheets[0]->id)->value('worked_minutes');
        $hours = DB::table('attendance_records')->where('employee_id', $who->id)->count() * 60;
        $say('a week approved while its hours are corrected', $round, $approved === $hours, $said, "{$approved} minutes approved, {$hours} recorded", null);
    }

    $who = $record();
    $type = LeaveType::create(['team_id' => $team->id, 'name' => 'Race leave', 'slug' => 'race-leave', 'annual_days' => 5, 'carry_over_days' => 0, 'is_paid' => true, 'enforce_balance' => true]);
    $monday = Carbon::parse(LocalTime::today())->startOfYear()->addMonths(1)->next('Monday');
    $asked = array_map(fn (int $i) => LeaveRequest::create(['team_id' => $team->id, 'employee_id' => $who->id, 'leave_type_id' => $type->id, 'type' => 'race-leave', 'start_date' => $monday->copy()->addWeeks($i), 'end_date' => $monday->copy()->addWeeks($i)->addDays(2), 'status' => 'pending', 'requested_by' => $owner->id])->id, range(0, 5));
    $said = six('leave', $ids + ['requests' => $asked]);
    $found = DB::table('leave_requests')->whereIn('id', $asked)->where('status', 'approved')->count();
    $say('six requests of three days approved with five days left', $round, $found === 1, $said, "{$found} approved", 1);

    $candidate = User::factory()->create(['email' => 'race-'.$uuid().'@example.test']);
    $offers = array_map(function (int $i) use ($team, $candidate, $owner): int {
        $role = Vacancy::forceCreate(['team_id' => $team->id, 'title' => "Welder {$i}", 'description' => 'x', 'work_type' => 'full_time', 'arrangement' => 'on_site', 'pay_basis' => 'undisclosed', 'openings' => 1, 'status' => 'published', 'created_by' => $owner->id]);
        $application = Application::forceCreate(['team_id' => $team->id, 'vacancy_id' => $role->id, 'user_id' => $candidate->id, 'stage' => 'offer', 'stage_changed_at' => now()]);

        return Offer::forceCreate(['team_id' => $team->id, 'application_id' => $application->id, 'created_by' => $owner->id, 'job_title' => 'Welder', 'pay_basis' => 'undisclosed', 'currency' => 'ZAR', 'starts_on' => now()->addMonth()->toDateString(), 'status' => 'sent', 'sent_at' => now()])->id;
    }, range(0, 5));
    $said = six('hire', $ids + ['user' => $candidate->id, 'offers' => $offers]);
    $found = [DB::table('employees')->where('team_id', $team->id)->where('user_id', $candidate->id)->count(), DB::table('positions')->where('team_id', $team->id)->where('title', 'Welder')->count()];
    $say('one person accepts six offers of one business', $round, $found === [1, 1], $said, "{$found[0]} employee, {$found[1]} position", null);

    $contract = app(Engagements::class)->create($record('contractor'), ['kind' => array_key_first(Engagement::KINDS), 'title' => 'Fence', 'rate_basis' => array_key_first(Engagement::RATE_BASES), 'starts_on' => now()->toDateString()], $owner->id);
    $said = six('invoice', $ids + ['engagement' => $contract->id]);
    $found = DB::table('contractor_invoices')->where('engagement_id', $contract->id)->count();
    $say('one invoice recorded six times', $round, $found === 1, $said, "{$found} invoice", 1);

    $milestone = EngagementMilestone::forceCreate(['team_id' => $team->id, 'engagement_id' => $contract->id, 'title' => 'Gate', 'status' => 'submitted', 'submitted_at' => now()]);
    $said = six('milestone', $ids + ['milestone' => $milestone->id]);
    $found = $audits('milestone.approved', $milestone->id) + $audits('milestone.rejected', $milestone->id);
    $say('one piece of work approved and sent back at once', $round, $found === 1, $said, "{$found} decision", 1);

    $plan = ImprovementPlan::forceCreate(['team_id' => $team->id, 'employee_id' => $record()->id, 'manager_user_id' => $owner->id, 'title' => 'On time', 'concern' => 'Late', 'standard' => 'On time', 'support' => 'Coaching', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->toDateString(), 'status' => 'active', 'created_by' => $owner->id]);
    $said = six('plan', $ids + ['plan' => $plan->id]);
    $say('one plan finished and cancelled at once', $round, true, $said, (string) DB::table('improvement_plans')->where('id', $plan->id)->value('status'), 1);

    $said = six('skill', $ids);
    $found = DB::table('profile_skills')->whereIn('professional_profile_id', DB::table('professional_profiles')->where('user_id', $owner->id)->pluck('id'))->count();
    $say('one first skill added six times', $round, $found === 1, $said, "{$found} skill", 6);

    $month = Carbon::parse(LocalTime::today())->subMonths(3)->startOfMonth();
    $said = six('payroll', $ids + ['from' => $month->toDateString(), 'to' => $month->copy()->endOfMonth()->toDateString()]);
    $found = DB::table('payroll_runs')->where('team_id', $team->id)->count();
    $say('one month signed off six times', $round, $found === 1, $said, "{$found} sign-off", 6);
}
exit($bad === 0 ? 0 : 1);
