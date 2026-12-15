<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\Sessions\AgeLine;
use App\Enums\Sessions\ProgramAudience;

/**
 * Who can come to a session (docs/design.md EVT-1, AGE-4, R570): one group, in one shape wherever it is
 * stated or read. It holds who the session is for, everyone or members, and the line for each age band that
 * has one. A program states it for every session of it. The certifications
 * needed first join it when they are built.
 */
final readonly class WhoCanCome
{
    /**
     * @param  ProgramAudience  $audience  Who it is for.
     * @param  AgeLines  $ageLines  The line for each age band that has one; a band with none reads alone.
     */
    public function __construct(
        public ProgramAudience $audience,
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
