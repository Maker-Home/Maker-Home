<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a void takes back in the books (docs/design.md PAY-15, QBO-3): the object its record's posting made.
 */
final readonly class AccountingVoided
{
    /**
     * @param  string  $externalType  The books' type of the object, as the plugin answered it.
     * @param  string  $externalId  The books' id of the object.
     */
    public function __construct(
        public string $externalType,
        public string $externalId,
    ) {}
}
