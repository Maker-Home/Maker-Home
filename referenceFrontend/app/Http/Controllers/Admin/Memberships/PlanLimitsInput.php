<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\AreaSummary;
use App\ApiClient\HoursPeriod;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\ApiClient\SetPlanAreasRequest;
use App\ApiClient\SetPlanHoursRequest;
use App\ApiClient\SetPlanHoursRequestHours;
use App\ApiClient\Weekday;
use App\Support\Admin\HoursInput;
use Illuminate\Http\Request;

/**
 * The groups Areas and Hours of a plan's form (docs/design.md MEM-3, ACC-16), the new plan's and the
 * plan's Edit alike (resources/views/admin/memberships/planAreasFields.blade.php and planHoursFields.blade.php).
 * Areas is a tick for each area, under {@see AREAS}, sent whole to setPlanAreas, none ticked being every
 * area; Hours is the rows of {@see HoursInput}, sent whole to setPlanHours, none being every hour. Each
 * group carries, inside its own fieldset, what it was drawn with ({@see DRAWN_AREAS}, {@see DRAWN_HOURS}):
 * a group drawn disabled sends nothing, not even that, so it is never sent; and a group sent as it was
 * drawn is not sent, so only a group that changed calls its operation. The order of the ticks and the rows
 * is not a change: the server keeps neither.
 */
final readonly class PlanLimitsInput
{
    /** The field that carries the ids of the areas ticked. */
    public const string AREAS = 'areaIds';

    /** The field that carries the areas the group was drawn with, as {@see areasSignature()} writes them. */
    public const string DRAWN_AREAS = 'drawnAreas';

    /** The field that carries the hours the group was drawn with, as {@see hoursSignature()} writes them. */
    public const string DRAWN_HOURS = 'drawnHours';

    /**
     * The areas a plan grants, as its group Areas carries them, or as the form was sent with them; none for a new plan.
     *
     * @param  ?Plan  $plan  The plan as read; null for a new one.
     * @param  ?string  $sent  What the form was sent with as drawn, where it is drawn again from what was sent; null otherwise.
     */
    public static function drawnAreas(?Plan $plan, ?string $sent = null): string
    {
        if ($sent !== null) {
            return $sent;
        }

        return self::areasSignature($plan === null ? [] : array_map(static fn (AreaSummary $area): string => $area->id, $plan->areas));
    }

    /**
     * The hours of a plan, as its group Hours carries them, or as the form was sent with them; none for a new plan.
     *
     * @param  ?Plan  $plan  The plan as read; null for a new one.
     * @param  ?string  $sent  What the form was sent with as drawn, where it is drawn again from what was sent; null otherwise.
     */
    public static function drawnHours(?Plan $plan, ?string $sent = null): string
    {
        if ($sent !== null) {
            return $sent;
        }

        return self::hoursSignature($plan === null ? [] : array_map(static fn (HoursPeriod $period): array => [
            'dayOfWeek' => $period->dayOfWeek instanceof Weekday ? $period->dayOfWeek->value : $period->dayOfWeek,
            'opens' => $period->opens,
            'closes' => $period->closes,
        ], $plan->hours));
    }

    /**
     * The areas to send: those ticked, in the order of the form, where the group was drawn and sent, and
     * what was ticked is not what it was drawn with.
     *
     * @param  Request  $request  The form's request.
     * @return ?SetPlanAreasRequest Null where there is nothing to send.
     */
    public static function areasToSet(Request $request): ?SetPlanAreasRequest
    {
        $drawn = $request->input(self::DRAWN_AREAS);
        if (! is_string($drawn)) {
            return null;
        }
        $ticked = $request->input(self::AREAS);
        $areaIds = array_values(array_filter(is_array($ticked) ? $ticked : [], is_string(...)));

        return self::areasSignature($areaIds) === $drawn ? null : new SetPlanAreasRequest($areaIds);
    }

    /**
     * The hours to send: every row not left blank, whole, where the group was drawn and sent, and the
     * periods typed are not those it was drawn with; with the place on the form of the row each came from.
     *
     * @param  Request  $request  The form's request.
     * @return array{body: SetPlanHoursRequest, rows: list<int>}|Refusal|null `malformed`, on its row, for a
     *                                                                        day that is none of the seven;
     *                                                                        null where there is nothing to send.
     */
    public static function hoursToSet(Request $request): array|Refusal|null
    {
        $drawn = $request->input(self::DRAWN_HOURS);
        if (! is_string($drawn)) {
            return null;
        }
        $sent = HoursInput::read($request);
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $typed = array_map(static fn (array $period): array => ['dayOfWeek' => $period['dayOfWeek']->value, 'opens' => $period['opens'], 'closes' => $period['closes']], $sent['periods']);
        if (self::hoursSignature($typed) === $drawn) {
            return null;
        }

        return ['body' => new SetPlanHoursRequest(array_map(
            static fn (array $period): SetPlanHoursRequestHours => new SetPlanHoursRequestHours($period['dayOfWeek'], $period['opens'], $period['closes']), $sent['periods'])), 'rows' => $sent['rows']];
    }

    /**
     * Areas as one text, in no order.
     *
     * @param  list<string>  $areaIds  The areas' ids.
     */
    private static function areasSignature(array $areaIds): string
    {
        sort($areaIds);

        return implode(' ', $areaIds);
    }

    /**
     * Periods as one text, in no order.
     *
     * @param  list<array{dayOfWeek: string, opens: string, closes: string}>  $periods  The periods.
     */
    private static function hoursSignature(array $periods): string
    {
        $each = array_map(static fn (array $period): string => $period['dayOfWeek'].' '.$period['opens'].' '.$period['closes'], $periods);
        sort($each);

        return implode(';', $each);
    }
}
