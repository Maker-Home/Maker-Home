<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A payment plugin that an import source's payments could be refunded through (PAY-10,
 * ADM-18), with whether it can be chosen and why not.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Sample Pay', 'available' => true, 'reason' => null])]
final readonly class PaymentsSettingsChoice
{
    /**
     * @param  PublicId  $id  The plugin's id, which the setting names it by.
     * @param  string  $name  The plugin's name.
     * @param  bool  $available  Whether it can be chosen.
     * @param  ?string  $reason  Why it cannot be chosen, in a few words for the page, such as "Off. Enable it on its page first." or "Can't refund charges made elsewhere."; null where it can.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $available,
        public ?string $reason,
    ) {}
}
