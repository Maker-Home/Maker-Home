<?php

declare(strict_types=1);

namespace App\Services\Hardware;

use App\Enums\Hardware\HardwareLocationType;
use App\Http\Resources\Hardware\CheckInTablet;
use App\Http\Resources\Hardware\HardwareLocation;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use Illuminate\Database\Eloquent\Collection;

/**
 * The answers for check-in tablets on a class's page (docs/design.md HW-11): the one place a tablet's answer
 * for pointing is put together, each fact read once for all the tablets, where each stands as the Hardware
 * page reads it ({@see HardwareService::getDetails()}) and what each reaches now ({@see PointedEvents}). Of a
 * tablet that reaches another class, it says only that it is not idle.
 */
final readonly class CheckInTabletResources
{
    /**
     * @param  HardwareService  $hardware  Where each tablet stands.
     * @param  PointedEvents  $pointed  The class each tablet reaches now.
     */
    public function __construct(
        private HardwareService $hardware,
        private PointedEvents $pointed,
    ) {}

    /**
     * The answer for one tablet, as it now stands.
     *
     * @param  Hardware  $tablet  The tablet, saved.
     * @param  Event  $event  The class whose page asks.
     */
    public function one(Hardware $tablet, Event $event): CheckInTablet
    {
        return $this->of([$tablet], $this->pointed->reachedBy([$tablet]), $event)[0];
    }

    /**
     * The answers for some tablets, in their order.
     *
     * @param  list<Hardware>  $tablets  The tablets, saved.
     * @param  array<int, Event>  $reached  The class each reaches now, by its row key; one that reaches none is left out.
     * @param  Event  $event  The class whose page asks.
     * @return list<CheckInTablet>
     */
    public function of(array $tablets, array $reached, Event $event): array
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
                $reaches?->id === $event->id,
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
