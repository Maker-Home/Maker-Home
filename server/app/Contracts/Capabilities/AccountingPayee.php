<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Accounting\AccountingPayeeType;

/**
 * The books' id for a person, which a posting made or found (docs/design.md QBO-3, QBO-4): kept on the
 * person, so every later posting refers to it and none makes a second.
 */
final readonly class AccountingPayee
{
    /**
     * @param  string  $personId  This system's id of the person.
     * @param  AccountingPayeeType  $type  A customer or a vendor.
     * @param  string  $reference  The books' id.
     * @param  string  $name  The name the books show.
     */
    public function __construct(
        public string $personId,
        public AccountingPayeeType $type,
        public string $reference,
        public string $name,
    ) {}
}
