<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\AccessArea;
use App\ApiClient\AreaHoursAbove;
use App\ApiClient\AreaRequirement;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\HoursPeriod;
use App\ApiClient\PlaceAgeLine;
use App\ApiClient\PlaceRequirement;
use App\ApiClient\PostalAddress;
use App\ApiClient\Reference;
use App\ApiClient\Tool;
use App\ApiClient\ToolSessionMode;

/**
 * A tool or an area as the admin pages draw it (ACC-29, ACC-12): the two
 * records share their facts but one each, so the Tools page and the Areas page, and a tool's page and an
 * area's, share their templates. A tool names the area it belongs to; an area names the area it is inside
 * and its address. A value taken from an area above names that area. Its requirements are the
 * certifications it lists or has attached, and those an area above marks as required (CERT-2). A tool or
 * an area read alone also lists what a person must have to be there, agreements signed and the ID check:
 * an area's own and those of each area above, naming that area; a tool's, which lists none of its own,
 * those of its area and each area above, or of the areas at the top for a tool in no area, each naming
 * its area (ACC-30). Its age lines are its own line for each band
 * and the line in force there, with the area above that sets it (AGE-4). A tool also says whether it is
 * in use and how its sessions run (ACC-9). An area read alone gives its own weekly hours and those of
 * each area above it that has hours, the nearest first (ACC-16).
 */
final readonly class PlaceShown
{
    /**
     * @param  HardwareLocationType  $type  Whether it is a tool or an area.
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  ?Reference  $area  For a tool, the area it belongs to; for an area, the area it is inside; null for none.
     * @param  ?PostalAddress  $address  For an area, the address in force; null for none, and for a tool.
     * @param  ?Reference  $addressFrom  The area above its address is taken from; null where it is its own, or there is none.
     * @param  bool  $inService  Whether it is in service, by its own mark and every mark above it.
     * @param  ?string  $outOfServiceReason  The reason of the mark in force; null while in service.
     * @param  ?\DateTimeImmutable  $outOfServiceSince  When the mark in force was made; null while in service.
     * @param  ?Reference  $outOfServiceFrom  The area whose mark it is; null where the mark is its own, or there is none.
     * @param  ?list<Hardware>  $hardware  The hardware located there, where the API gave it; null otherwise.
     * @param  bool  $retired  Whether it is retired.
     * @param  ?list<PlaceRequirement>  $requirements  The certifications it requires, its own and those from above, where the API gave them; null otherwise.
     * @param  ?list<PlaceAgeLine>  $ageLines  Its line for every age band, youngest first, where the API gave them; null otherwise.
     * @param  ?string  $etag  Its version tag as the API gave it, which a form that changes it sends back (RecordTags); null where the page drew it without one.
     * @param  ?bool  $inUse  For a tool, whether a session is open at it now (ACC-9); null for an area.
     * @param  ToolSessionMode|string|null  $sessionMode  For a tool, how its sessions run; null for an area.
     * @param  ?int  $sessionSeconds  For a tool, how long a session runs, in seconds; null for an area.
     * @param  ?list<HoursPeriod>  $hours  For an area read alone, its own weekly hours, empty for every hour; null otherwise.
     * @param  ?list<AreaHoursAbove>  $hoursAbove  For an area read alone, each area above it that has hours, the nearest first, with those hours; null otherwise.
     * @param  ?list<AreaRequirement>  $areaRequirements  For a tool read alone, or an area read alone or as a row of the list, the agreements and the ID check asked there: an area's own first, then each from an area above, the nearest first; a tool's each from its area, the nearest first; null otherwise.
     */
    public function __construct(
        public HardwareLocationType $type,
        public string $id,
        public string $name,
        public ?Reference $area,
        public ?PostalAddress $address,
        public ?Reference $addressFrom,
        public bool $inService,
        public ?string $outOfServiceReason,
        public ?\DateTimeImmutable $outOfServiceSince,
        public ?Reference $outOfServiceFrom,
        public ?array $hardware,
        public bool $retired,
        public ?array $requirements = null,
        public ?array $ageLines = null,
        public ?string $etag = null,
        public ?bool $inUse = null,
        public ToolSessionMode|string|null $sessionMode = null,
        public ?int $sessionSeconds = null,
        public ?array $hours = null,
        public ?array $hoursAbove = null,
        public ?array $areaRequirements = null,
    ) {}

    /**
     * A tool as the pages draw it.
     *
     * @param  Tool  $tool  The tool, as the API answered it.
     * @param  ?list<AreaRequirement>  $requirements  Every row of its list of requirements, as its read's include and its list gave them; null where they were not read.
     */
    public static function ofTool(Tool $tool, ?array $requirements = null): self
    {
        return new self(HardwareLocationType::Tool, $tool->id, $tool->name, $tool->area, null, null, $tool->inService, $tool->outOfServiceReason, $tool->outOfServiceSince, $tool->outOfServiceInheritedFrom, self::pieces($tool->hardware), $tool->retiredAt !== null, self::requirements($tool->certifications), self::ageLines($tool->ageLines), $tool->etag, $tool->inUse, $tool->sessionMode, $tool->sessionSeconds,
            areaRequirements: $requirements);
    }

    /**
     * An area as the pages draw it.
     *
     * @param  AccessArea  $area  The area, as the API answered it.
     */
    public static function ofArea(AccessArea $area): self
    {
        return new self(HardwareLocationType::Area, $area->id, $area->name, $area->parent, $area->address, $area->addressInheritedFrom, $area->inService, $area->outOfServiceReason, $area->outOfServiceSince, $area->outOfServiceInheritedFrom, self::pieces($area->hardware), $area->retiredAt !== null, self::requirements($area->certifications), self::ageLines($area->ageLines), $area->etag,
            hours: $area->hours, hoursAbove: $area->hoursAbove, areaRequirements: self::areaRequirements($area->requirements));
    }

    /**
     * Whether it carries a mark of its own, which Return to service lifts.
     */
    public function markedHere(): bool
    {
        return ! $this->inService && $this->outOfServiceFrom === null;
    }

    /**
     * Its own address, which its form starts from; null where it has none.
     */
    public function ownAddress(): ?PostalAddress
    {
        return $this->addressFrom === null ? $this->address : null;
    }

    /**
     * The pieces of hardware the API gave, each of its type.
     *
     * @param  ?array<mixed>  $hardware  As the client read it; null where the API left it out.
     * @return ?list<Hardware>
     */
    private static function pieces(?array $hardware): ?array
    {
        return $hardware === null ? null : array_values(array_filter($hardware, static fn (mixed $piece): bool => $piece instanceof Hardware));
    }

    /**
     * The requirements the API gave, each of its type.
     *
     * @param  ?array<mixed>  $requirements  As the client read them; null where they were left out.
     * @return ?list<PlaceRequirement>
     */
    private static function requirements(?array $requirements): ?array
    {
        return $requirements === null ? null : array_values(array_filter($requirements, static fn (mixed $one): bool => $one instanceof PlaceRequirement));
    }

    /**
     * The agreements and the ID check a tool's or an area's read gave, each of its type.
     *
     * @param  ?array<mixed>  $requirements  As the client read them; null where they were left out.
     * @return ?list<AreaRequirement>
     */
    private static function areaRequirements(?array $requirements): ?array
    {
        return $requirements === null ? null : array_values(array_filter($requirements, static fn (mixed $one): bool => $one instanceof AreaRequirement));
    }

    /**
     * The age lines the API gave, each of its type.
     *
     * @param  ?array<mixed>  $lines  As the client read them; null where they were left out.
     * @return ?list<PlaceAgeLine>
     */
    private static function ageLines(?array $lines): ?array
    {
        return $lines === null ? null : array_values(array_filter($lines, static fn (mixed $one): bool => $one instanceof PlaceAgeLine));
    }
}
