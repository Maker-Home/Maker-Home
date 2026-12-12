<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Memberships\MembershipStatus;

/**
 * A membership as a source gives it (docs/design.md MIG-2, MIG-14), read from a record by
 * {@see ImportFields}. A record may give its last paid day and no first day of that span, as a source
 * that keeps only the day the present term runs to does: the import then brings the span it saw itself.
 * Whether it is in force is a yes or no, and a record that does not carry it is in force; a record that
 * carries anything else there is refused, so nobody is brought as a member or as none on a guess.
 */
final readonly class ImportedMembership
{
    /**
     * @param  string  $externalId  The source's id for it.
     * @param  string  $personReference  The source's id for the person who holds it.
     * @param  string  $planReference  The source's id for its plan.
     * @param  ?string  $startsOn  The first day of its paid span, `Y-m-d`; null when the source gives none.
     * @param  ?string  $paidThrough  Its last paid day, `Y-m-d`; null for no end.
     * @param  ?MembershipStatus  $status  The status the source gives it, where it gives one.
     * @param  bool  $paidThroughGiven  Whether the record carries its last paid day at all: a field the
     *                                  record does not carry is not given, which is not the same as no end.
     * @param  bool  $inForce  Whether the source counts it as held now.
     * @param  ?string  $memberSince  The first day the person ever became a member, as the source says,
     *                                `Y-m-d`; null where it gives none. Kept, never acted on.
     * @param  ?bool  $renewsAutomatically  Whether the source says it renews automatically; null where it
     *                                      says nothing. Kept, never acted on.
     */
    public function __construct(
        public string $externalId,
        public string $personReference,
        public string $planReference,
        public ?string $startsOn,
        public ?string $paidThrough,
        public ?MembershipStatus $status,
        public bool $paidThroughGiven = true,
        public bool $inForce = true,
        public ?string $memberSince = null,
        public ?bool $renewsAutomatically = null,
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
        $memberSince = ImportFields::day($fields, ImportFields::MEMBER_SINCE);
        if ($startsOn === false || $paidThrough === false || $memberSince === false) {
            return 'One of its days is not a day.';
        }
        $inForce = $fields[ImportFields::IN_FORCE] ?? true;
        if (! is_bool($inForce)) {
            return 'Whether it is in force is not a yes or no.';
        }
        $renews = $fields[ImportFields::RENEWS_AUTOMATICALLY] ?? null;
        if ($startsOn !== null && $paidThrough !== null && $paidThrough < $startsOn) {
            return 'Its last paid day is before its first.';
        }
        $status = ImportFields::text($fields, ImportFields::STATUS);

        return new self(
            $record->externalId,
            $person,
            $plan,
            $startsOn,
            $paidThrough,
            $status === null ? null : MembershipStatus::tryFrom($status),
            array_key_exists(ImportFields::PAID_THROUGH, $fields),
            $inForce,
            $memberSince,
            is_bool($renews) ? $renews : null,
        );
    }
}
