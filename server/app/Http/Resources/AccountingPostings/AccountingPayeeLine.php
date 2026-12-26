<?php

declare(strict_types=1);

namespace App\Http\Resources\AccountingPostings;

use App\Enums\Accounting\AccountingPayeeType;
use App\Support\Contract\Example;

/**
 * The books' id for a person (QBO-3, QBO-4): as a customer or a vendor, at one accounting
 * plugin, with the name the books show.
 */
#[Example(['plugin' => 'Sample Books', 'type' => 'customer', 'reference' => 'C-1042', 'name' => 'Sample Q. Member'])]
final readonly class AccountingPayeeLine
{
    /**
     * @param  string  $plugin  The accounting plugin, by its name.
     * @param  AccountingPayeeType  $type  Customer or vendor.
     * @param  string  $reference  The books' own id for the person.
     * @param  string  $name  The name the books show.
     */
    public function __construct(
        public string $plugin,
        public AccountingPayeeType $type,
        public string $reference,
        public string $name,
    ) {}
}
