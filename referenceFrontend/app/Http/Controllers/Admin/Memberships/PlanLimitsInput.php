<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ChangePlanRequest;
use App\ApiClient\CreatePlanRequest;
use App\ApiClient\HoursPeriodInput;
use App\ApiClient\Omitted;
use App\ApiClient\Plan;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Support\Admin\HoursInput;
use Illuminate\Http\Request;

/**
 * The groups Areas and Hours of a plan's form (docs/design.md MEM-3, ACC-16), the new plan's and the
 * plan's Edit alike (resources/views/admin/memberships/planAreasFields.blade.php and planHoursFields.blade.php).
 * Areas is a tick for each area, under {@see AREAS}, sent whole as the plan's field `areaIds`, none ticked
 * being every area; Hours is the rows of {@see HoursInput}, sent whole as its field `hours`, none being every
 * hour, each inside the one createPlan or changePlan call
 * ({@see createWithLimits()}, {@see changeWithLimits()}). Each group carries, inside
 * its own fieldset, what it was drawn with ({@see DRAWN_AREAS}, {@see DRAWN_HOURS}): a group drawn disabled
 * sends nothing, not even that, so it is never sent; and a group sent as it was drawn is not sent, so only a
 * group that changed is in the call. The order of the ticks and the rows is not a change: the server keeps
 * neither.
 */
final readonly class PlanLimitsInput
{
    /** The field that carries the ids of the areas ticked. */
    public const string AREAS = 'areaIds';

    /** The field that carries the areas the group was drawn with, as {@see areasSignature()} writes them. */
    public const string DRAWN_AREAS = 'drawnAreas';

    /** The field that carries the hours the group was drawn with, as {@see HoursInput::signature()} writes them. */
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

        return self::areasSignature($plan === null ? [] : array_map(static fn (Reference $area): string => $area->id, $plan->areas));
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

        return HoursInput::drawn($plan === null ? [] : $plan->hours);
    }

    /**
     * The areas to send: those ticked, in the order of the form, where the group was drawn and sent, and
     * what was ticked is not what it was drawn with.
     *
     * @param  Request  $request  The form's request.
     * @return ?list<string> The areas' ids; null where there is nothing to send.
     */
    public static function areasToSet(Request $request): ?array
    {
        $drawn = $request->input(self::DRAWN_AREAS);
        if (! is_string($drawn)) {
            return null;
        }
        $ticked = $request->input(self::AREAS);
        $areaIds = array_values(array_filter(is_array($ticked) ? $ticked : [], is_string(...)));

        return self::areasSignature($areaIds) === $drawn ? null : $areaIds;
    }

    /**
     * The hours to send: every row not left blank, whole, where the group was drawn and sent, and the
     * periods typed are not those it was drawn with; with the place on the form of the row each came from.
     *
     * @param  Request  $request  The form's request.
     * @return array{body: list<HoursPeriodInput>, rows: list<int>}|Refusal|null `invalidArgument`, on its row, for a
     *                                                                           day that is none of the seven;
     *                                                                           null where there is nothing to send.
     */
    public static function hoursToSet(Request $request): array|Refusal|null
    {
        $sent = HoursInput::changed($request, self::DRAWN_HOURS);
        if (! is_array($sent)) {
            return $sent;
        }

        return ['body' => array_map(
            static fn (array $period): HoursPeriodInput => new HoursPeriodInput($period['dayOfWeek'], $period['opens'], $period['closes']), $sent['periods']), 'rows' => $sent['rows']];
    }

    /**
     * A plan's change with the areas and the hours, each where it is to be sent; null where nothing is.
     *
     * @param  ?ChangePlanRequest  $change  The plan's own fields that changed; null where none did.
     * @param  ?list<string>  $areaIds  The areas, from {@see areasToSet()}; null to leave them out.
     * @param  ?array{body: list<HoursPeriodInput>, rows: list<int>}  $hours  The hours, from {@see hoursToSet()}; null to leave them out.
     */
    public static function changeWithLimits(?ChangePlanRequest $change, ?array $areaIds, ?array $hours): ?ChangePlanRequest
    {
        if ($change === null && $areaIds === null && $hours === null) {
            return null;
        }

        return new ChangePlanRequest(...self::limited($change === null ? [] : get_object_vars($change), $areaIds, $hours));
    }

    /**
     * The plan to make, with the areas and the hours where any was given.
     *
     * @param  CreatePlanRequest  $plan  The plan's own fields.
     * @param  ?list<string>  $areaIds  The areas, from {@see areasToSet()}; null to leave them out.
     * @param  ?array{body: list<HoursPeriodInput>, rows: list<int>}  $hours  The hours, from {@see hoursToSet()}; null to leave them out.
     */
    public static function createWithLimits(CreatePlanRequest $plan, ?array $areaIds, ?array $hours): CreatePlanRequest
    {
        return new CreatePlanRequest(...self::limited(get_object_vars($plan), $areaIds, $hours));
    }

    /**
     * A body's fields by name, with the areas and the hours put in where each is to be sent.
     *
     * @param  array<string, mixed>  $fields  The body's fields by name.
     * @param  ?list<string>  $areaIds  The areas; null to leave them out.
     * @param  ?array{body: list<HoursPeriodInput>, rows: list<int>}  $hours  The hours; null to leave them out.
     * @return array<string, mixed>
     */
    private static function limited(array $fields, ?array $areaIds, ?array $hours): array
    {
        return [...$fields, 'areaIds' => $areaIds ?? Omitted::Field, 'hours' => $hours === null ? Omitted::Field : $hours['body']];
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
}
