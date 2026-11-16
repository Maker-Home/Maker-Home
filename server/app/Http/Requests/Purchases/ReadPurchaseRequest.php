<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Support\Contract\Describes;

/**
 * The input of reading a purchase: its secret, in the query (docs/design.md PAY-2).
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
final class ReadPurchaseRequest extends PurchaseSecretRequest {}
