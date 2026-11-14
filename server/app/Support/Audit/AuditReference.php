<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Contracts\AuditedRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * What a column that refers to another row refers to, declared on the record model beside its audit
 * classes (docs/design.md SEC-10, AUD-9).
 *
 * A row key never leaves the server, and the trail is read by admins through the API, so an entry never
 * holds one. A reference to another record is kept as that record's public id, before and after, looked
 * up in the transaction that made the change. A reference to a working table's row, or to anything
 * with no public id, is withheld: the entry says it changed and holds no value.
 */
final readonly class AuditReference
{
    /**
     * @param  ?class-string<Model&AuditedRecord>  $record  The record model referred to; null when withheld.
     * @param  bool  $makesItTheirs  Whether the person referred to is one the record belongs to, so it is in
     *                               their history (AUD-7): a household's payer, a guardian.
     * @param  bool  $sharesIt  Whether the record referred to belongs to this record's person as well, so
     *                          their history follows it: a household member's place and its household.
     */
    private function __construct(public ?string $record, public bool $makesItTheirs = false, public bool $sharesIt = false) {}

    /**
     * A reference to a record, kept as its public id.
     *
     * @param  class-string<Model&AuditedRecord>  $record  The record model referred to.
     */
    public static function toRecord(string $record): self
    {
        return new self($record);
    }

    /**
     * A reference to a person the record belongs to, beside the one its `person_id` names: the record is
     * in that person's history too (AUD-7), such as a household's payer or a guardian.
     *
     * @param  class-string<Model&AuditedRecord>  $record  The person's record model.
     */
    public static function toOwner(string $record): self
    {
        return new self($record, makesItTheirs: true);
    }

    /**
     * A reference to a record that belongs to this record's person as well: their history follows it to
     * that record and to what refers to it, such as a household member's place to the household and its
     * memberships.
     *
     * @param  class-string<Model&AuditedRecord>  $record  The record model referred to.
     */
    public static function toShared(string $record): self
    {
        return new self($record, sharesIt: true);
    }

    /**
     * A reference to a row with no public id, such as a working table's: recorded as changed, no value.
     */
    public static function withheld(): self
    {
        return new self(null);
    }
}
