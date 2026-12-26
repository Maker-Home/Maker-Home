<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/** The input of canceling a purchase that is not paid: its secret (PAY-2). */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE'])]
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
final class CancelPurchaseRequest extends PurchaseSecretRequest {}
