<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonFields;

/**
 * A record: an Eloquent model that is written only through the audit path (docs/design.md AUD-1).
 *
 * A record model implements this and uses the traits {@see Audited} and
 * {@see HasPublicId}, which give it everything here but its audit classes.
 */
interface AuditedRecord
{
    /**
     * The audit class of every column of the model's table but its row key (AUD-9), declared once, on the
     * model; the created-at and updated-at Laravel writes need none ({@see auditColumnClasses()}). A
     * column without one is refused at the save, and a test fails for it.
     *
     * @return array<string, AuditClass> Column name to its class.
     */
    public static function auditClasses(): array;

    /**
     * The audit class of every column as the audit path reads it (AUD-9): the model's own declaration,
     * with its created-at and updated-at columns excluded where it declares no class for them.
     *
     * @return array<string, AuditClass> Column name to its class.
     */
    public static function auditColumnClasses(): array;

    /**
     * What each column that refers to another row refers to (SEC-10): every column named `<thing>_id`
     * but `public_id`, and every column of a foreign key. One without a declaration is refused at the
     * save, and a test fails for it. The entry holds the referred record's public id, or no value.
     *
     * @return array<string, AuditReference> Column name to what it refers to.
     */
    public static function auditReferences(): array;

    /**
     * Which sensitive columns are fields of a person, whose, and where each one's visibility class is
     * declared (AUD-7, AUD-9): whoever may see the field on that person reads its kept-apart values in
     * the trail. Null for a record none of whose fields is a person's, whose kept-apart values nobody
     * reads.
     */
    public static function auditPersonFields(): ?PersonFields;

    /**
     * The ordinary columns that name the record where its public id does not (AUD-7): each is written in
     * every entry of a change, before and after, even where it did not change, so an entry says which
     * record it is about, and one record's entries are found by that name across rows that replaced one
     * another. None for most records.
     *
     * @return list<string> Column names, each of the class ordinary.
     */
    public static function auditNamingFields(): array;

    /**
     * The column that refers to the record this row belongs to, for a row the trail names through that record
     * (AUD-7): an invoice's line by its invoice, a session's instructor by its session. It is one of
     * {@see auditReferences()}, and the record it refers to has a name of its own. Null for a record the trail
     * names by its own name or by one its part works out.
     */
    public static function auditParent(): ?string;

    /**
     * The type of record, as the trail names it: `person`, `membership`.
     */
    public function getAuditRecordType(): string;
}
