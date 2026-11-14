<?php

declare(strict_types=1);

namespace App\Support\Ledger;

/**
 * The short reference an invoice or a payment is named by to people (decision 9 of the plan): the first
 * characters of its random public id. There is no counter, so nobody can count invoices by their
 * references (SEC-10). It names the record to a person; the public id names it to the API.
 */
final class LedgerReferences
{
    /** How many characters of the public id a reference keeps. */
    public const int LENGTH = 8;

    /**
     * The reference of a record.
     *
     * @param  string  $publicId  The record's public id.
     */
    public static function of(string $publicId): string
    {
        return substr($publicId, 0, self::LENGTH);
    }
}
