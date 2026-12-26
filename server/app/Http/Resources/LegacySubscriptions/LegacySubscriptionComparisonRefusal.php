<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Contract\Example;

/**
 * Why a payment plugin's subscription payments could not be read for the comparison (MIG-35):
 * its code, and its words for a person, as the plugin gave them once they were held.
 */
#[Example(['code' => 'pluginUnavailable', 'message' => 'The payment company did not answer. Try again in a few minutes.'])]
final readonly class LegacySubscriptionComparisonRefusal
{
    /**
     * @param  RefusalCode  $code  What stopped the read.
     * @param  string  $message  What to do, in words for a person.
     */
    public function __construct(
        public RefusalCode $code,
        public string $message,
    ) {}
}
