<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Support\Contract\Example;

/**
 * One payment plugin's yes or no in one column of the payment settings (PAY-4, ADM-18), and
 * why a yes cannot be given it where it cannot.
 */
#[Example(['allowed' => true, 'reason' => null])]
final readonly class PaymentsSettingsColumn
{
    /**
     * @param  bool  $allowed  Whether it has a yes in this column.
     * @param  ?string  $reason  Why a yes cannot be given it here, in a few words for the page, such as "Can't take payments at checkout."; null where one can.
     */
    public function __construct(
        public bool $allowed,
        public ?string $reason,
    ) {}
}
