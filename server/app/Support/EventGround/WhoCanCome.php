<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;

/**
 * Who can come to an event (docs/design.md EVT-1, AGE-4, R570): one group, in one shape wherever it is
 * stated or read. It holds who the event is for, everyone or members, and the line for each age band that
 * has one. A course states it for every class of it, and a general event states its own. The certifications
 * needed first join it when they are built.
 */
final readonly class WhoCanCome
{
    /**
     * @param  EventAudience  $audience  Who it is for.
     * @param  AgeLines  $ageLines  The line for each age band that has one; a band with none reads alone.
     */
    public function __construct(
        public EventAudience $audience,
        public AgeLines $ageLines,
    ) {}

    /**
     * Whether two groups say the same.
     *
     * @param  self  $other  The other group.
     */
    public function sameAs(self $other): bool
    {
        $lines = static function (AgeLines $lines): array {
            $all = array_map(static fn (AgeLine $line): string => $line->value, $lines->all());
            ksort($all);

            return $all;
        };

        return $this->audience === $other->audience && $lines($this->ageLines) === $lines($other->ageLines);
    }
}
