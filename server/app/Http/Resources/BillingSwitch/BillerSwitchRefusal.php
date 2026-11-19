<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Enums\Catalogue\RefusalCode;

/**
 * One reason a membership cannot be switched to this system now (docs/design.md MIG-14): the code and
 * the words the switch would be refused with.
 */
final readonly class BillerSwitchRefusal
{
    /**
     * @param  RefusalCode  $code  The refusal's code.
     * @param  string  $message  What the admin can't do, and what to do first.
     */
    public function __construct(
        public RefusalCode $code,
        public string $message,
    ) {}
}
