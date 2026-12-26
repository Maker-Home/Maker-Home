<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A row of the payment settings' matrix (PAY-4, ADM-18): a payment plugin that is on, with
 * whether it fits and its yes or no in each of the three columns.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Sample Pay', 'fits' => true, 'unfitReason' => null])]
final readonly class PaymentsSettingsPlugin
{
    /**
     * @param  PublicId  $id  The plugin's id, which the matrix names it by.
     * @param  string  $name  The plugin's name.
     * @param  bool  $fits  Whether it fits this version of the system; one that does not is used for nothing.
     * @param  ?string  $unfitReason  Why it does not fit, for an admin; null where it fits.
     * @param  PaymentsSettingsColumn  $recurringCharges  Whether it is offered to customers at checkout for membership dues and other recurring charges.
     * @param  PaymentsSettingsColumn  $singlePayments  Whether it is offered to customers at checkout for single payments.
     * @param  PaymentsSettingsColumn  $adminCharges  Whether an admin may charge to it for someone else.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $fits,
        public ?string $unfitReason,
        public PaymentsSettingsColumn $recurringCharges,
        public PaymentsSettingsColumn $singlePayments,
        public PaymentsSettingsColumn $adminCharges,
    ) {}
}
