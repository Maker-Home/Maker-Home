<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\PaymentAbility;
use App\Support\Refusal;

/**
 * The calls of {@see PaymentAbility::ListsSavedMethods} (docs/design.md MIG-12): the saved
 * methods that already exist in the payment company's account, with the customer each belongs to there, read a
 * page at a time so the core can tie each to a person. It only reads.
 */
interface SavedMethodListing
{
    /**
     * Read one page of the saved methods in the account.
     *
     * @param  PaymentPageRequest  $request  Which page.
     * @return PaymentMethodPage|Refusal A refusal with code `invalidArgument` for a cursor it did not give;
     *                                   `unavailable` when it cannot be asked now.
     */
    public function listSavedMethods(PaymentPageRequest $request): PaymentMethodPage|Refusal;
}
