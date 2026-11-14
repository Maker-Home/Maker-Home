<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportKind;

/**
 * Which page of which records an import asks a source for (docs/design.md MIG-2, MIG-29). A refresh of
 * one person names the people it wants by the source's own ids: their records of people, or the records
 * of memberships whose person is one of them. A source may read only those, as few calls as it can; one
 * that reads everything is still right, since the import keeps only what it asked for.
 *
 * An outline is asked only of a source that declares `readsOutlines`, and only for invoices and payments:
 * each record as the source's lists show it, with its id, its payer, its days, its amounts, the day it was
 * voided, and the moment the source says it last changed as the record's `changedAt` (the moment it was
 * made where it never changed). An outline carries no line of an invoice and nothing of what a payment
 * pays, and every record of the kind is given, so the list is whole.
 */
final readonly class ImportRequest
{
    /** The most records one page holds. */
    public const int MAXIMUM_LIMIT = 500;

    /**
     * @param  ImportKind  $kind  The kind of record.
     * @param  ?string  $cursor  The `nextCursor` of the page before; null for the first page.
     * @param  ?\DateTimeImmutable  $changedSince  Only records changed since then, from a source that declares it can.
     * @param  int  $limit  The most records, 1 to {@see MAXIMUM_LIMIT}.
     * @param  ?list<string>  $onlyPeople  The source's ids of the only people whose records are wanted; null for every record.
     * @param  bool  $outline  Whether each record is wanted as an outline; false for the records in full.
     *
     * @throws \InvalidArgumentException When the limit is out of range.
     */
    public function __construct(
        public ImportKind $kind,
        public ?string $cursor = null,
        public ?\DateTimeImmutable $changedSince = null,
        public int $limit = 100,
        public ?array $onlyPeople = null,
        public bool $outline = false,
    ) {
        if ($limit < 1 || $limit > self::MAXIMUM_LIMIT) {
            throw new \InvalidArgumentException('A page holds 1 to '.self::MAXIMUM_LIMIT.' records.');
        }
    }
}
