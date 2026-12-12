<?php

declare(strict_types=1);

namespace App\Contracts\Activity;

use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Activity\ActivitySources;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedBound;

/**
 * One type of line in a person's activity (docs/design.md ADM-2, R525, P6): the part that keeps the
 * records implements one and adds it to {@see ActivitySources} under its type, from its own
 * service provider, so the activity part names no other part.
 *
 * A source reads the records its part already keeps and writes nothing: no line is stored. It is asked
 * only for a caller who holds its permission for the person, and, where it asks a reauthentication, only once the
 * caller has given a recent one. Its lines come in the order of {@see MergedBound}: newest first, and at
 * one moment by their record's public id, byte by byte, the greater first, so that the lines after one of
 * its own are found again from that line's moment and record. Under a mirror of the bound they come the
 * other way, oldest first. A source that throws is left out of the page and logged, and the
 * other types answer.
 */
interface ActivitySource
{
    /**
     * The type of line it gives.
     */
    public function type(): ActivityType;

    /**
     * The permissions that show its lines: its own part's, asked of the caller for the person, either one
     * answering, the every-record key first and its mine twin where a relationship gives it.
     *
     * @return list<Permission>
     */
    public function permissions(): array;

    /**
     * Whether its lines are held back from a caller who has not given a recent reauthentication, as the access
     * record's are (SEC-59).
     */
    public function isReauthenticationRequired(): bool;

    /**
     * The person's lines that the bound lets through, in its direction, at most the limit.
     *
     * @param  Person  $person  The person, as the path named them.
     * @param  MergedBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give, at least 1.
     * @return list<ActivityLine>
     */
    public function listLines(Person $person, MergedBound $bound, int $limit): array;

    /**
     * How many lines it gives of the person on every page together, for the list's total (API-5): its own
     * queries counted, each to one past the count's limit ({@see CursorPager::cappedCount()}), and the
     * lines it derives counted as it derives them. It counts the lines {@see listLines()} gives this caller.
     *
     * @param  Person  $person  The person, as the path named them.
     */
    public function count(Person $person): int;
}
