<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Contract\Example;

/**
 * One reason a membership cannot be switched to this system now (MIG-14): the code and
 * the words the switch would be refused with.
 */
#[Example(['code' => 'noSavedMethod', 'message' => 'This member has no card saved. Ask them to save one, or give a reason to switch them anyway.'])]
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
