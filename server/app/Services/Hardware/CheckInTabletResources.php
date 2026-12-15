<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Hardware\HardwareLocationType;
use App\Http\Resources\Hardware\CheckInTablet;
use App\Http\Resources\Hardware\HardwareLocation;
use App\Models\Hardware\Hardware;
use App\Models\Sessions\Session;
use Illuminate\Database\Eloquent\Collection;

/**
 * The answers for check-in tablets on a session's page (docs/design.md HW-11): the one place a tablet's answer
 * for pointing is put together, each fact read once for all the tablets, where each stands as the Hardware
 * page reads it ({@see HardwareService::getDetails()}) and what each reaches now ({@see PointedSessions}). Of a
 * tablet that reaches another class, it says only that it is not idle.
 */
final readonly class CheckInTabletResources
{
    /**
     * @param  HardwareService  $hardware  Where each tablet stands.
     * @param  PointedSessions  $pointed  The class each tablet reaches now.
     */
    public function __construct(
        private HardwareService $hardware,
        private PointedSessions $pointed,
    ) {}

    /**
     * The answer for one tablet, as it now stands.
     *
     * @param  Hardware  $tablet  The tablet, saved.
     * @param  Session  $session  The class whose page asks.
     */
    public function one(Hardware $tablet, Session $session): CheckInTablet
    {
        return $this->of([$tablet], $this->pointed->reachedBy([$tablet]), $session)[0];
    }

    /**
     * The answers for some tablets, in their order.
     *
     * @param  list<Hardware>  $tablets  The tablets, saved.
     * @param  array<int, Session>  $reached  The class each reaches now, by its row key; one that reaches none is left out.
     * @param  Session  $session  The class whose page asks.
     * @return list<CheckInTablet>
     */
    public function of(array $tablets, array $reached, Session $session): array
    {
        $details = $this->hardware->getDetails($tablets);
        (new Collection($tablets))->load(['area', 'tool']);
        $resources = [];
        foreach ($tablets as $tablet) {
            $reaches = $reached[$tablet->id] ?? null;
            $resources[] = new CheckInTablet(
                $tablet->publicId(),
                $tablet->name,
                self::location($tablet),
                $details[$tablet->id]->state,
                $reaches?->id === $session->id,
                $reaches === null,
            );
        }

        return $resources;
    }

    /**
     * Where a tablet is located: an area, a tool, or nowhere.
     *
     * @param  Hardware  $tablet  The tablet, its area and its tool read.
     */
    private static function location(Hardware $tablet): ?HardwareLocation
    {
        return match (true) {
            $tablet->area !== null && $tablet->area_id !== null => new HardwareLocation(HardwareLocationType::Area, $tablet->area->publicId(), $tablet->area->name),
            $tablet->tool !== null && $tablet->tool_id !== null => new HardwareLocation(HardwareLocationType::Tool, $tablet->tool->publicId(), $tablet->tool->name),
            default => null,
        };
    }
}
