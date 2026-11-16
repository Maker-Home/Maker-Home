<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * Why an include a page asked for beside a record was not given, though the caller may be given it
 * (docs/design.md API-25, R579): it waits until the caller confirms it is them, or the server could not
 * read it just then and it may be asked for again. The card draws the sentence in its place.
 */
enum IncludeStatus: string
{
    /** Held back until the caller confirms it is them. */
    case Waiting = 'waiting';

    /** Offered and not given: the server could not read it just then. */
    case Failed = 'failed';

    /**
     * What the card says in its place.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::Waiting => 'Confirm it is you to see this.',
            self::Failed => 'This could not be read just now.',
        };
    }
}
