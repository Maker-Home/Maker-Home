<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * The one place the frontend reads the mark of the practice class (docs/design.md EVT-48, POR-21): the server
 * gives the practice class and every record under it ids that begin with one prefix, and no other record's id
 * begins so. The card and the lists draw the practice class as any class, and read the mark only where the
 * design says: its banner, Start over and Take the tour on its card, and its place in the lists.
 */
final readonly class PracticeId
{
    /** What every id of the practice class begins with. */
    public const string PREFIX = 'p0';

    /** The practice class's own id, the same for every person the server gives it to. */
    public const string SESSION = 'p0Cls000';

    /**
     * Whether an id is one of the practice class's.
     *
     * @param  string  $id  The id.
     */
    public static function is(string $id): bool
    {
        return str_starts_with($id, self::PREFIX);
    }
}
