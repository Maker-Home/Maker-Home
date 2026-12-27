<?php

declare(strict_types=1);

namespace App\Http\Resources\Tools;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Access\ToolSessionMode;
use App\Enums\Tools\ToolInclude;
use App\Http\Resources\Access\PlaceRequirement;
use App\Http\Resources\Areas\PlaceAgeLine;
use App\Http\Resources\Hardware\Hardware;
use App\Http\Resources\Reference;
use App\Models\Areas\Area as AreaRecord;
use App\Models\Tools\Tool as ToolRecord;
use App\Services\Access\PlaceRequirements;
use App\Services\Places\PlaceResources;
use App\Support\Areas\AreaChain;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PublicId;
use App\Support\Sessions\AgeLineSettings;

/**
 * A tool, as the API gives it (ACC-29, ACC-12): a machine that people use and that
 * access is controlled to, how its sessions run, whether it is in use, the certifications it requires and what it is to the caller. One shape for its read, a row of
 * its list and every write to it.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'CNC router', 'inService' => true, 'outOfServiceReason' => null, 'outOfServiceSince' => null, 'inUse' => false, 'sessionMode' => 'onOnly', 'sessionSeconds' => 14400, 'retiredAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class Tool
{
    /**
     * @param  PublicId  $id  The tool's id.
     * @param  string  $name  What the organization calls it, 1 to 100 characters.
     * @param  ?Reference  $area  The area it belongs to, whose steward looks after it; null for none, which makes it a system admin's.
     * @param  bool  $inService  False while it, its area or an area above that is marked out of service, when every access check from hardware located at it is refused. Derived.
     * @param  ?string  $outOfServiceReason  The reason given with the mark in force, its own or the nearest above, one line that whoever stands there reads; null while in service. Derived.
     * @param  ?\DateTimeInterface  $outOfServiceSince  When the mark in force was made; null while in service. Derived.
     * @param  ?Reference  $outOfServiceInheritedFrom  The area whose mark it is; null where the mark is its own, or there is none. Derived.
     * @param  bool  $inUse  Whether it has an open session now, when a scan by anyone but its holder at the reader that opened it is refused; it names nobody. Derived.
     * @param  ToolSessionMode  $sessionMode  How its sessions run: `onOnly`, on only for a set time, which the holder's scan again extends, or `onAndOff`, which the holder's scan again ends.
     * @param  int  $sessionSeconds  How long a session runs, in seconds, from 60 to 86400; an allowed check at it opens one for this long.
     * @param  ?list<Hardware>  $hardware  The hardware located at it, by name, at most eight pieces, each as its own read gives it. Given by the read alone, and left out for a caller who may not see hardware there (`access.hardware.view`).
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is not. A retired tool takes no change.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?list<PlaceRequirement>  $certifications  The certifications a person must hold to use it: those it lists, by name, then each one an area above marks as required, the nearest area first; at most ten of its own and ten from each area above. Given by the read alone.
     * @param  ?ToolYours  $yours  What it is to the caller now, as the access decision answers for them at it. Given by the read alone, and left out for a caller who is no person. Derived.
     * @param  ?list<PlaceAgeLine>  $ageLines  The line for every age band as the bands are set now, youngest first: its own, alone where it has none, and the line in force, the strictest of its own and of each area above it, since a line on an area holds for everything inside it. Given by the read alone.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<ToolInclude>  $includable  Every include this caller may be given for this tool, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<ToolInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        #[References('area')] public ?Reference $area,
        #[Derived] public bool $inService,
        #[Derived] public ?string $outOfServiceReason,
        #[Derived] public ?\DateTimeInterface $outOfServiceSince,
        #[Derived] #[References('area')] public ?Reference $outOfServiceInheritedFrom,
        #[Derived] public bool $inUse,
        public ToolSessionMode $sessionMode,
        public int $sessionSeconds,
        /** @var list<Hardware>|null The hardware located at it, by name, at most eight pieces, each as its own read gives it. Given by the read alone, and left out for a caller who may not see hardware there (`access.hardware.view`). */
        #[ReadAlone] #[MayBeLeftOut] #[AtMost(PlaceResources::MOST_HARDWARE)] public ?array $hardware,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        /** @var list<PlaceRequirement>|null The certifications a person must hold to use it: those it lists, by name, then each one an area above marks as required, the nearest area first; at most ten of its own and ten from each area above. Given by the read alone. */
        #[ReadAlone] #[AtMost(PlaceRequirements::MOST * (1 + AreaRecord::MOST_LEVELS))] public ?array $certifications = null,
        /** @var ToolYours|null What it is to the caller now, as the access decision answers for them at it. Given by the read alone, and left out for a caller who is no person. */
        #[ReadAlone] #[MayBeLeftOut] #[Derived] public ?ToolYours $yours = null,
        /** @var list<PlaceAgeLine>|null The line for every age band as the bands are set now, youngest first: its own, alone where it has none, and the line in force, the strictest of its own and of each area above it, since a line on an area holds for everything inside it. Given by the read alone. */
        #[ReadAlone] #[AtMost(AgeLineSettings::MOST)] public ?array $ageLines = null,
        /** @var array<string, object> */
        #[IncludeDependent(ToolInclude::class)] public ?array $included = null,
        /** @var list<ToolInclude> */
        #[IncludeDependent(ToolInclude::class)] public ?array $includable = null,
        /** @var list<ToolInclude> */
        #[IncludeDependent(ToolInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The tool with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a tool among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<ToolInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof ToolInclude));
    }

    /**
     * The answer for a tool, the chain of its area read already.
     *
     * @param  ToolRecord  $tool  The tool, saved.
     * @param  AreaChain  $chain  Its area and every area above it; empty for a tool in no area.
     * @param  bool  $inUse  Whether it has an open session now.
     * @param  ?list<Hardware>  $hardware  The hardware located at it; null for a row, or a caller who may not see it.
     * @param  ?list<PlaceRequirement>  $certifications  The certifications it requires; null for a row.
     * @param  ?ToolYours  $yours  What it is to the caller; null for a row, or a caller who is no person.
     * @param  ?list<PlaceAgeLine>  $ageLines  Its line for every band; null for a row.
     */
    public static function of(ToolRecord $tool, AreaChain $chain, bool $inUse, ?array $hardware, ?array $certifications = null, ?ToolYours $yours = null, ?array $ageLines = null): self
    {
        $mark = $chain->markAt($tool);

        return new self(
            $tool->publicId(),
            $tool->name,
            Reference::ofAny($chain->areas[0] ?? null),
            $mark === null,
            $mark?->out_of_service_reason,
            $mark?->out_of_service_since,
            $mark instanceof AreaRecord ? Reference::ofAny($mark) : null,
            $inUse,
            $tool->sessionMode(),
            $tool->sessionSeconds(),
            $hardware,
            $tool->retired_at,
            $tool->created_at,
            $tool->updated_at,
            $certifications,
            $yours,
            $ageLines,
        );
    }
}
