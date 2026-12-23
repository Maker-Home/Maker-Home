<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Support\Contract\Describes;

/** The input of canceling a purchase that is not paid: its secret (PAY-2). */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
final class CancelPurchaseRequest extends PurchaseSecretRequest {}
