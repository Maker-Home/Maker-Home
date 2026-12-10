<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What the books hold of a record once it is posted (docs/design.md PAY-15, QBO-10): the object made or
 * found by its reference, the address a person opens it at, its short key, and the ids of the people it
 * made or found.
 */
final readonly class AccountingPosted
{
    /**
     * @param  string  $externalType  The books' type of the object, such as a sales receipt; empty for a void, which makes none.
     * @param  string  $externalId  The books' id of it; empty for a void.
     * @param  ?string  $externalLink  The https address a person opens it at in the books; null for none.
     * @param  ?string  $docNumber  The short key it carries, by which a later try finds it; null for none.
     * @param  list<AccountingPayee>  $payees  The ids the books gave the people it is of, made or found.
     */
    public function __construct(
        public string $externalType,
        public string $externalId,
        public ?string $externalLink = null,
        public ?string $docNumber = null,
        public array $payees = [],
    ) {}
}
