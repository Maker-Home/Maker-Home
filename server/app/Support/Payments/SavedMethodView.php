<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Models\Payments\PaymentMethod;
use App\Support\PublicId;

/**
 * A saved method with what an answer names of it (docs/design.md PAY-3, PAY-20): whose it is, the
 * plugin of the payment company that keeps it, and whether it runs out before the next renewal it would pay.
 */
final readonly class SavedMethodView
{
    /**
     * @param  PaymentMethod  $method  The method.
     * @param  PublicId  $personId  Whose it is.
     * @param  PublicId  $pluginId  The plugin of the payment company that keeps it.
     * @param  bool  $runsOutBeforeNextRenewal  Whether it expires before the next renewal of a membership its person pays for here.
     */
    public function __construct(
        public PaymentMethod $method,
        public PublicId $personId,
        public PublicId $pluginId,
        public bool $runsOutBeforeNextRenewal,
    ) {}
}
