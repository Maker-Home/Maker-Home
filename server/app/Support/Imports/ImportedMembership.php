<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Memberships\Standing;

/**
 * A membership as a source gives it (docs/design.md MIG-2, MIG-14), read from a record by
 * {@see ImportFields}.
 */
final readonly class ImportedMembership
{
    /**
     * @param  string  $outsideId  The source's id for it.
     * @param  string  $personReference  The source's id for the person who holds it.
     * @param  string  $planReference  The source's id for its plan.
     * @param  ?string  $startsOn  The first day of its paid span, `Y-m-d`; null when the source gives none.
     * @param  ?string  $paidThrough  Its last paid day, `Y-m-d`; null for no end.
     * @param  ?Standing  $standing  The standing the source gives it, where it gives one.
     * @param  bool  $paidThroughGiven  Whether the record carries its last paid day at all: a field the
     *                                  record does not carry is not given, which is not the same as no end.
     */
    public function __construct(
        public string $outsideId,
        public string $personReference,
        public string $planReference,
        public ?string $startsOn,
        public ?string $paidThrough,
        public ?Standing $standing,
        public bool $paidThroughGiven = true,
    ) {}

    /**
     * Read a record of memberships.
     *
     * @param  ImportedRecord  $record  The record.
     * @return self|string The membership, or why the record cannot be one.
     */
    public static function from(ImportedRecord $record): self|string
    {
        $fields = $record->fields;
        $person = ImportFields::text($fields, ImportFields::PERSON_REFERENCE);
        $plan = ImportFields::text($fields, ImportFields::PLAN_REFERENCE);
        if ($person === null || $plan === null) {
            return 'It does not name its person and its plan.';
        }
        $startsOn = ImportFields::day($fields, ImportFields::STARTS_ON);
        $paidThrough = ImportFields::day($fields, ImportFields::PAID_THROUGH);
        if ($startsOn === false || $paidThrough === false) {
            return 'One of its days is not a day.';
        }
        if ($startsOn === null && $paidThrough !== null) {
            return 'It has a last paid day and no first day.';
        }
        if ($startsOn !== null && $paidThrough !== null && $paidThrough < $startsOn) {
            return 'Its last paid day is before its first.';
        }
        $standing = ImportFields::text($fields, ImportFields::STANDING);

        return new self($record->outsideId, $person, $plan, $startsOn, $paidThrough, $standing === null ? null : Standing::tryFrom($standing), array_key_exists(ImportFields::PAID_THROUGH, $fields));
    }
}
