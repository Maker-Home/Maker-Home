<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Support\Contract\Describes;

/**
 * The input of completing a purchase with nothing to pay: its secret (docs/design.md PAY-2).
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
final class CompletePurchaseRequest extends PurchaseSecretRequest {}
