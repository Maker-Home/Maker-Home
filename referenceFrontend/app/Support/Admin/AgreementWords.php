<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * What a document's Signing card says of an agreement (docs/design.md AGR-1, AGR-3, CNT-7): whether it
 * holds memberships and how long a signature counts, each one sentence; and the paragraphs a version of
 * an agreement kept as typed is drawn in. Every word is worked out from what the API answered, and
 * decides nothing.
 */
final readonly class AgreementWords
{
    /**
     * How long a signature counts, as a sentence.
     *
     * @param  ?int  $days  Whole days a signature counts; null for signatures that never run out.
     */
    public static function lifetime(?int $days): string
    {
        return match (true) {
            $days === null => 'A signature never runs out.',
            $days === 1 => 'A signature counts for 1 day.',
            default => 'A signature counts for '.$days.' days.',
        };
    }

    /**
     * Whether an agreement holds memberships until it is signed, as a sentence, with the day it holds them
     * from.
     *
     * @param  ?string  $from  The day it holds memberships from, as the API writes a date; null for none.
     */
    public static function holds(?string $from): string
    {
        return $from === null ? 'Holds no membership.' : 'Holds a membership until it is signed, from '.MembershipWords::day($from).'.';
    }

    /**
     * A text kept as typed cut into the paragraphs a page draws: one a line, the empty ones left out.
     *
     * @param  string  $text  The text, exactly as the API keeps it.
     * @return list<string>
     */
    public static function paragraphs(string $text): array
    {
        $lines = preg_split('/\R/u', $text) ?: [$text];

        return array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== ''));
    }
}
