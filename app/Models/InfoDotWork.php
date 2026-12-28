<?php

namespace App\Models;

use App\Services\InfoDot\HrWorkReceiver;
use Dot\Connect\Work\WorkUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A step of a business process in InfoDot that is done here (work contract 0.4.1): the source names the step, and the
 * checklist is the onboarding or offboarding it started or joined. Read only by the work receiver and the checklist page,
 * both of which filter by team themselves, so this model carries no team scope.
 *
 * @property int $id
 * @property int $team_id
 * @property string $source
 * @property int|null $lifecycle_checklist_id
 * @property string|null $link
 * @property string|null $context
 * @property-read LifecycleChecklist|null $checklist
 */
class InfoDotWork extends Model
{
    protected $table = 'infodot_work';

    protected $guarded = ['id'];

    /**
     * Where InfoDot explains this step: only a step InfoDot sent, on the site its own link leads to. InfoDot decides there who
     * may read it; nothing about the work goes along.
     */
    public function stepHelpUrl(): ?string
    {
        if (preg_match('/^infodot:process-step:([0-9a-f-]{36})$/', (string) $this->source, $step) !== 1) {
            return null;
        }

        $site = parse_url((string) $this->link);

        return is_array($site) && ($site['scheme'] ?? null) === 'https' && isset($site['host']) ? 'https://'.$site['host'].'/steps/'.$step[1].'/help' : null;
    }

    /**
     * Tell InfoDot where the steps behind this checklist stand, straight after the response. A failure is left for
     * InfoDot's own check, which asks again within a minute.
     */
    public static function reportFor(int $checklistId): void
    {
        if (! self::where('lifecycle_checklist_id', $checklistId)->exists()) {
            return;
        }

        dispatch(function () use ($checklistId) {
            self::where('lifecycle_checklist_id', $checklistId)->get()
                ->each(fn (self $work) => app(WorkUpdates::class)->tryReport($work->source, HrWorkReceiver::receipt($work)));
        })->afterResponse();
    }

    /** @return BelongsTo<LifecycleChecklist, $this> */
    public function checklist(): BelongsTo
    {
        return $this->belongsTo(LifecycleChecklist::class, 'lifecycle_checklist_id');
    }
}
