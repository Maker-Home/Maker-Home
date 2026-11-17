<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * What the Agreements page says of an agreement (docs/design.md AGR-1, AGR-3): how long a signature
 * counts and whether it holds memberships, in plain words. Every word is worked out from what the API
 * answered, and decides nothing.
 */
final readonly class AgreementWords
{
    /**
     * How long a signature counts, in words.
     *
     * @param  ?int  $days  Whole days a signature counts; null for signatures that never run out.
     */
    public static function lifetime(?int $days): string
    {
        return match (true) {
            $days === null => 'Never expires',
            $days === 1 => 'For 1 day',
            default => 'For '.$days.' days',
        };
    }

    /**
     * Whether an agreement holds memberships until it is signed, in words, with the day it holds them
     * from.
     *
     * @param  ?string  $from  The day it holds memberships from, as the API writes a date; null for none.
     */
    public static function holds(?string $from): string
    {
        if ($from === null) {
            return 'No';
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);

        return 'From '.($day === false ? $from : $day->format('F j, Y'));
    }

    /**
     * An agreement's text cut into the paragraphs a page draws: one a line, the empty ones left out.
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
