<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Contracts\Permissions\ScopedRecord;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * What is under a subject of a scoped token, said by the part that owns the subject (docs/design.md
 * API-24, SEC-32, SEC-33): a recovery case's part says that the case's invoices and charges are under it,
 * though the ledger and the payments part were built before it and know nothing of cases. A record of a
 * part built after its subject says so itself ({@see ScopedRecord}). Each part registers, from its own
 * service provider, for the type of record its subjects are; the permission function asks the record
 * first and then here, and a record no entry answers for is under no subject.
 */
final class RecordsUnderSubjects
{
    /** @var array<class-string<Model>, list<Closure(object, Model): bool>> */
    private array $entries = [];

    /**
     * Register how to tell whether a record is under a subject of one type.
     *
     * @param  class-string<Model>  $subject  The model of the subjects.
     * @param  Closure(object, Model): bool  $isUnder  Whether a record is under one of those subjects.
     */
    public function add(string $subject, Closure $isUnder): void
    {
        $this->entries[$subject][] = $isUnder;
    }

    /**
     * Whether some entry for the subject's type says the record is under it.
     *
     * @param  object  $record  The record asked about.
     * @param  Model  $subject  The record a token was issued for.
     */
    public function isUnder(object $record, Model $subject): bool
    {
        foreach ($this->entries[$subject::class] ?? [] as $isUnder) {
            if ($isUnder($record, $subject)) {
                return true;
            }
        }

        return false;
    }
}
