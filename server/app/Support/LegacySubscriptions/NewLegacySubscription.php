<?php

declare(strict_types=1);

namespace App\Support\LegacySubscriptions;

use App\Support\Memberships\Money;

/**
 * What an admin makes a legacy subscription with by hand (docs/design.md PAY-53): the plugin whose payment
 * company runs it, the membership it pays for, and what is known of it at the company.
 */
final readonly class NewLegacySubscription
{
    /**
     * @param  string  $pluginId  The plugin's public id.
     * @param  string  $membershipId  The membership's public id.
     * @param  ?string  $providerReference  The payment company's own id for it; null where it is not known yet.
     * @param  ?string  $payerEmail  The payer's email address at the payment company; null where it is not known.
     * @param  ?Money  $amount  The amount it takes; null where it is not known.
     * @param  ?int  $intervalMonths  The months each payment is for; null where it is not known.
     */
    public function __construct(
        public string $pluginId,
        public string $membershipId,
        public ?string $providerReference,
        public ?string $payerEmail,
        public ?Money $amount,
        public ?int $intervalMonths,
    ) {}
}
