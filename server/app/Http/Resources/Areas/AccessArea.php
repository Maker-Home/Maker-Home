<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Http\Resources\Access\PlaceRequirement;
use App\Http\Resources\Hardware\Hardware;
use App\Http\Resources\Hours\HoursPeriod;
use App\Http\Resources\People\PostalAddress;
use App\Http\Resources\Reference;
use App\Models\Areas\Area;
use App\Services\Access\PlaceRequirements;
use App\Services\Places\PlaceResources;
use App\Services\Requirements\Requirements;
use App\Support\Areas\AreaChain;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Hours\WeeklyHours;
use App\Support\PublicId;
use App\Support\Sessions\AgeLineSettings;

/**
 * An area, as the API gives it (ACC-29, ACC-12): a place that access is
 * controlled to, such as a site, a building, a shop or a room. One shape for its read, a row of its list
 * and every write to it. What it takes from the areas above it stands beside a field ending
 * `InheritedFrom`, which names the area it is taken from and is null where the value is its own.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Wood shop', 'inService' => true, 'outOfServiceReason' => null, 'outOfServiceSince' => null, 'retiredAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class AccessArea
{
    /**
     * @param  PublicId  $id  The area's id.
     * @param  string  $name  What the organization calls it, 1 to 100 characters.
     * @param  ?Reference  $parent  The area it sits inside; null at the top, where it is a building or a site. Named to whoever is given the area, though reading that area asks its own permission.
     * @param  ?PostalAddress  $address  The address in force: its own, or the nearest one above. Null where none has one. Derived.
     * @param  ?Reference  $addressInheritedFrom  The area above that the address is taken from; null where it is its own, or there is none. Derived.
     * @param  bool  $inService  False while it, or an area above it, is marked out of service, when every access check from hardware located at it or inside it is refused. Derived.
     * @param  ?string  $outOfServiceReason  The reason given with the mark in force, its own or the nearest above, one line that whoever stands there reads; null while in service. Derived.
     * @param  ?\DateTimeInterface  $outOfServiceSince  When the mark in force was made; null while in service. Derived.
     * @param  ?Reference  $outOfServiceInheritedFrom  The area above whose mark it is; null where the mark is its own, or there is none. Derived.
     * @param  ?list<Hardware>  $hardware  The hardware located at it, by name, at most eight pieces, each as its own read gives it. Given by the read alone, and left out for a caller who may not see hardware there (`access.hardware.view`).
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is not. A retired area takes no change.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?list<PlaceRequirement>  $certifications  The certifications attached to it, by name, each saying whether it marks it as required, then each one an area above marks as required, the nearest area first; at most ten of its own and ten from each area above. A person who holds one attached to it, or to anything inside it, may come in, and nobody without each required one. Given by the read alone.
     * @param  list<AreaRequirement>  $requirements  What a person must have to be in it or to use anything inside it: its own, in order, then what each area above lists, the nearest first, each agreement and the ID check once. `from` names the area above it comes from. Given by the read and on each row of the list.
     * @param  ?list<PlaceAgeLine>  $ageLines  The line for every age band as the bands are set now, youngest first: its own, alone where it has none, and the line in force, the strictest of its own and of each area above it, since a line on an area holds for everything inside it, this one included. Given by the read alone.
     * @param  ?list<HoursPeriod>  $hours  Its own weekly hours, Monday first, then by the time each period opens; empty for every hour. Times are wall-clock in the organization's time zone, `24:00` is the end of the day, and a period past midnight is two. An area's hours hold for everything inside it, every area and tool there, beside the hours of the plan a person comes in on; a session's registration and a session pass keep to their session's window and never to an area's hours. Given by the read alone.
     * @param  ?list<AreaHoursAbove>  $hoursAbove  Each area above it that has hours of its own, the nearest first, with those hours, which hold for this area too. Empty where none above has hours. Given by the read alone. Derived.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[References('area')] public ?Reference $parent,
        #[Derived] public ?PostalAddress $address,
        #[Derived] #[References('area')] public ?Reference $addressInheritedFrom,
        #[Derived] public bool $inService,
        #[Derived] public ?string $outOfServiceReason,
        #[Derived] public ?\DateTimeInterface $outOfServiceSince,
        #[Derived] #[References('area')] public ?Reference $outOfServiceInheritedFrom,
        /** @var list<Hardware>|null The hardware located at it, by name, at most eight pieces, each as its own read gives it. Given by the read alone, and left out for a caller who may not see hardware there (`access.hardware.view`). */
        #[ReadAlone] #[MayBeLeftOut] #[AtMost(PlaceResources::MOST_HARDWARE)] public ?array $hardware,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        /** @var list<PlaceRequirement>|null The certifications attached to it, by name, each saying whether it marks it as required, then each one an area above marks as required, the nearest area first; at most ten of its own and ten from each area above. A person who holds one attached to it, or to anything inside it, may come in, and nobody without each required one. Given by the read alone. */
        #[ReadAlone] #[AtMost(PlaceRequirements::MOST * Area::MOST_LEVELS)] public ?array $certifications = null,
        /** @var list<AreaRequirement> What a person must have to be in it or to use anything inside it: its own, in order, then what each area above lists, the nearest first, each agreement and the ID check once. `from` names the area above it comes from. Given by the read and on each row of the list. */
        #[AtMost(Requirements::MOST * Area::MOST_LEVELS)] public array $requirements = [],
        /** @var list<PlaceAgeLine>|null The line for every age band as the bands are set now, youngest first: its own, alone where it has none, and the line in force, the strictest of its own and of each area above it, since a line on an area holds for everything inside it, this one included. Given by the read alone. */
        #[ReadAlone] #[AtMost(AgeLineSettings::MOST)] public ?array $ageLines = null,
        /** @var list<HoursPeriod>|null Its own weekly hours, Monday first, then by the time each period opens; empty for every hour. Times are wall-clock in the organization's time zone, `24:00` is the end of the day, and a period past midnight is two. An area's hours hold for everything inside it, every area and tool there, beside the hours of the plan a person comes in on; a session's registration and a session pass keep to their session's window and never to an area's hours. Given by the read alone. */
        #[ReadAlone] #[AtMost(WeeklyHours::MOST)] public ?array $hours = null,
        /** @var list<AreaHoursAbove>|null Each area above it that has hours of its own, the nearest first, with those hours, which hold for this area too. Empty where none above has hours. Given by the read alone. */
        #[ReadAlone] #[Derived] #[AtMost(Area::MOST_LEVELS)] public ?array $hoursAbove = null,
    ) {}

    /**
     * The answer for an area, its chain read already.
     *
     * @param  AreaChain  $chain  The area and every area above it, the area first.
     * @param  ?list<Hardware>  $hardware  The hardware located at it; null for a row, or a caller who may not see it.
     * @param  ?list<PlaceRequirement>  $certifications  The certifications it requires; null for a row.
     * @param  list<AreaRequirement>  $requirements  What a person must have to be in it.
     * @param  ?list<PlaceAgeLine>  $ageLines  Its line for every band; null for a row.
     * @param  ?list<HoursPeriod>  $hours  Its own hours; null for a row.
     * @param  ?list<AreaHoursAbove>  $hoursAbove  The hours of each area above it that has some, the nearest first; null for a row.
     *
     * @throws \LogicException When the chain is empty, which no area's is.
     */
    public static function of(AreaChain $chain, ?array $hardware, ?array $certifications = null, array $requirements = [], ?array $ageLines = null, ?array $hours = null, ?array $hoursAbove = null): self
    {
        $area = $chain->areas[0] ?? throw new \LogicException('An area is the first of its chain.');
        $holder = $chain->addressHolder();
        $mark = $chain->markHolder();

        return new self(
            $area->publicId(),
            $area->name,
            Reference::ofAny($chain->parent()),
            PostalAddress::of($holder?->ownAddress()),
            $holder === null || $holder->id === $area->id ? null : Reference::ofAny($holder),
            $mark === null,
            $mark?->out_of_service_reason,
            $mark?->out_of_service_since,
            $mark === null || $mark->id === $area->id ? null : Reference::ofAny($mark),
            $hardware,
            $area->retired_at,
            $area->created_at,
            $area->updated_at,
            $certifications,
            $requirements,
            $ageLines,
            $hours,
            $hoursAbove,
        );
    }
}
