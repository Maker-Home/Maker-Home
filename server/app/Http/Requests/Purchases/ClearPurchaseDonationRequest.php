<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Support\Contract\Describes;

/**
 * The input of taking the donation off a purchase: its secret, in the query (docs/design.md PAY-18).
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
final class ClearPurchaseDonationRequest extends PurchaseSecretRequest {}
