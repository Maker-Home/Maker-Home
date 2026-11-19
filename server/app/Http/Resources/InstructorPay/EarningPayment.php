<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\Contract\StringFormat;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * The payment a paid line of earnings is on (docs/design.md INS-6): its id and the day it was paid.
 */
#[Example(['id' => 'Ip7mZx2NvR9tLb4WpY8sHd', 'paidOn' => '2030-01-15'])]
final readonly class EarningPayment
{
    /**
     * @param  PublicId  $id  The payment's id.
     * @param  string  $paidOn  The day it was paid, in the organization's time zone.
     */
    public function __construct(
        public PublicId $id,
        #[Format(StringFormat::Date)] public string $paidOn,
    ) {}
}
