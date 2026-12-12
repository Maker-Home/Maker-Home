<?php

declare(strict_types=1);

namespace App\Support\Activity;

use App\Support\PublicId;

/**
 * One line of a person's activity as its source gives it (docs/design.md ADM-2, R525), read from a
 * record its part already keeps: what happened, when, which record says so, a few plain details, and,
 * where known, the place and the key that asked. Its type is its source's, so a line does not repeat it.
 *
 * A line never carries a secret: nothing scanned, no token, no value of a field the person's record
 * holds (LOG-3). Its details are plain text a client shows as it is, or puts into words by its key.
 */
final readonly class ActivityLine
{
    /**
     * @param  \BackedEnum  $what  What happened, as a case of the type's own list, which a client puts
     *                             into words: a scan let in or turned away, an invoice raised.
     * @param  \DateTimeImmutable  $at  The moment as the record holds it, to the microsecond.
     * @param  PublicId  $recordId  The record the line is read from.
     * @param  array<string, string>  $details  A few plain details, by lowerCamelCase names of the type's own:
     *                                          a reason, a type of credential, a channel.
     * @param  ?PublicId  $place  Where it happened, the area, where the record knows it; null otherwise.
     * @param  ?PublicId  $byKey  The integration key that asked, where the record keeps one, as a scan
     *                            keeps its reader's; null otherwise.
     */
    public function __construct(
        public \BackedEnum $what,
        public \DateTimeImmutable $at,
        public PublicId $recordId,
        public array $details = [],
        public ?PublicId $place = null,
        public ?PublicId $byKey = null,
    ) {}
}
