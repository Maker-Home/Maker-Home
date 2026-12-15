<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportType;
use App\Support\Imports\ImportFields;

/**
 * Which page of which records an import asks a source for (docs/design.md MIG-2, MIG-29). A refresh of
 * one person names the people it wants by the source's own ids: their records of people, or the records
 * of memberships whose person is one of them. A source may read only those, as few calls as it can; one
 * that reads everything is still right, since the import keeps only what it asked for.
 *
 * An outline is asked only of a source that declares `readsOutlines`, and only for invoices, payments and
 * sessions: each record as the source's lists show it. An invoice's or a payment's carries its id, its payer,
 * its days, its amounts, the day it was voided, and the moment the source says it last changed as the
 * record's `changedAt` (the moment it was made where it never changed), and no line of an invoice and
 * nothing of what a payment pays. A session's is the session as the source's list shows it: every field of an
 * session but its description and its start and end ({@see ImportFields}). Every record of the type is given, so
 * the list is whole.
 *
 * The import may ask for some records alone, by the source's own ids for them: for now only sessions, which
 * it then reads in full a few at a time. A source gives those and no other; one that gives every record
 * is still right, since the import keeps only what it asked for.
 *
 * A moment, `changedSince`, is given only to a source that declares `readsChangesSince`, by an incremental
 * run (MIG-6), in full or as outlines. A source given one answers at least every record of the type changed
 * since it, and may answer more, whole where it cannot narrow the type by a moment; the import takes nothing
 * from such an answer as gone. A refresh of one person is never given a moment by the import; a request may
 * still carry both, and a source given both answers the people named.
 */
final readonly class ImportRequest
{
    /** The most records one page holds. */
    public const int MAXIMUM_LIMIT = 500;

    /**
     * @param  ImportType  $type  The type of record.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  ?\DateTimeImmutable  $changedSince  At least every record changed since then, from a source that declares it reads so; null for every record.
     * @param  int  $limit  The most records, 1 to {@see MAXIMUM_LIMIT}.
     * @param  ?list<string>  $onlyPeople  The source's ids of the only people whose records are wanted; null for every record.
     * @param  bool  $outline  Whether each record is wanted as an outline; false for the records in full.
     * @param  ?list<string>  $onlyRecords  The source's ids of the only records of the type wanted; null for every record.
     *
     * @throws \InvalidArgumentException When the limit is out of range.
     */
    public function __construct(
        public ImportType $type,
        public ?string $cursor = null,
        public ?\DateTimeImmutable $changedSince = null,
        public int $limit = 100,
        public ?array $onlyPeople = null,
        public bool $outline = false,
        public ?array $onlyRecords = null,
    ) {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            throw new \InvalidArgumentException('A page holds 1 to '.self::MAXIMUM_LIMIT.' records.');
        }
    }
}
