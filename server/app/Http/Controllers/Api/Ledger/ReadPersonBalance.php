<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Http\Resources\Ledger\LedgerBalance;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;

/**
 * Read what a person owes and what they have in credit (docs/design.md PAY-5, PAY-32, PAY-41), each added
 * up from the ledger's rows as it is read. A member reads their own; who else may is the permission
 * function's (PRM-15).
 */
final readonly class ReadPersonBalance
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * The balance.
     *
     * @param  Person  $personId  The person the path named.
     */
    public function __invoke(Person $personId): LedgerBalance
    {
        return LedgerBalance::of($personId->publicId(), $this->reader->balance($personId));
    }
}
