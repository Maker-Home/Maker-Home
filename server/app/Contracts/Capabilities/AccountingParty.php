<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Accounting\AccountingPayeeType;

/**
 * Who a record of money is of (docs/design.md QBO-3, QBO-4): the person who paid or was paid, by this
 * system's id, with the name and email the books are given, and the references the books already gave
 * them. Nothing else of the person leaves: no address and no tax id.
 */
final readonly class AccountingParty
{
    /**
     * @param  string  $personId  This system's id of the person.
     * @param  string  $name  The name the books are given: the person's legal name.
     * @param  ?string  $email  The email the books are given; null where there is none.
     * @param  array<string, string>  $references  The books' own ids for the person, by {@see AccountingPayeeType} value.
     */
    public function __construct(
        public string $personId,
        public string $name,
        public ?string $email,
        public array $references = [],
    ) {}

    /**
     * The books' id for the person as a customer or a vendor; null where none is kept.
     *
     * @param  AccountingPayeeType  $type  Which.
     */
    public function reference(AccountingPayeeType $type): ?string
    {
        return $this->references[$type->value] ?? null;
    }
}
