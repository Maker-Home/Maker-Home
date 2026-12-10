<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Whose sales the books are given by the plugin (docs/design.md QBO-8): for each payment plugin whose sales
 * and refunds it posts, the moment its switch was turned on, from which its payments, refunds and payouts are
 * posted. Money taken by cash, check or transfer is posted whatever it says.
 */
final readonly class AccountingScope
{
    /**
     * @param  array<string, \DateTimeImmutable>  $postsSalesFrom  By payment plugin's name, the moment from which its sales are posted.
     * @param  string  $company  The books' own id of the company it posts to, by which the ids it gives people are kept, so ids of
     *                           one company are never used at another; empty while it is connected to none.
     */
    public function __construct(public array $postsSalesFrom = [], public string $company = '') {}

    /**
     * From when a payment plugin's sales are posted; null where they are not.
     *
     * @param  string  $paymentPlugin  The payment plugin's name.
     */
    public function salesFrom(string $paymentPlugin): ?\DateTimeImmutable
    {
        return $this->postsSalesFrom[$paymentPlugin] ?? null;
    }
}
