<?php

declare(strict_types=1);

namespace App\Http\Resources\Areas;

use App\Enums\Sessions\AgeLine;
use App\Http\Resources\Reference;
use App\Support\Access\AgeLineInForce;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * The line for one age band at a tool or an area, as the API gives it (AGE-2, AGE-4,
 * PRM-13): the band as the bands are set now, from the age it starts at up to, but not including, the age
 * it ends at; the place's own line; and the line in force, the strictest of its own and of each area above
 * it, since a line on an area holds for everything inside it.
 */
#[Example(['fromAge' => 16, 'untilAge' => 18, 'line' => 'withGuardian', 'lineInForce' => 'withGuardian'])]
final readonly class PlaceAgeLine
{
    /**
     * @param  int  $fromAge  The age the band starts at, in whole years: the band's name.
     * @param  ?int  $untilAge  The first age past the band; null for the last band, which has no upper end.
     * @param  AgeLine  $line  The place's own line for the band; alone where it has none.
     * @param  AgeLine  $lineInForce  The strictest of its own line and of each area above it: not at all, then with a guardian, then alone. Derived.
     * @param  ?Reference  $lineInForceFrom  The area above whose line is in force, the nearest where two are equally strict; null where it is the place's own, or every line is alone. Derived.
     */
    public function __construct(
        public int $fromAge,
        public ?int $untilAge,
        public AgeLine $line,
        #[Derived] public AgeLine $lineInForce,
        #[Derived] #[References('area')] public ?Reference $lineInForceFrom,
    ) {}

    /**
     * The answer for one band's line.
     *
     * @param  AgeLineInForce  $line  The band's line in force.
     */
    public static function of(AgeLineInForce $line): self
    {
        return new self($line->band->from, $line->band->until, $line->own, $line->inForce, Reference::ofAny($line->from));
    }

    /**
     * The answers for every band's line, in their order.
     *
     * @param  list<AgeLineInForce>  $lines  The lines.
     * @return list<self>
     */
    public static function list(array $lines): array
    {
        return array_map(self::of(...), $lines);
    }
}
