<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An import source on the payment settings page (PAY-10, ADM-18): the payment plugin its
 * payments are refunded through, and each payment plugin that could be chosen.
 */
#[Example(['name' => 'Sample import', 'pluginId' => 'Pm3xR7cV'])]
final readonly class PaymentsSettingsSource
{
    /**
     * @param  string  $name  The import source's name, which the setting is kept by.
     * @param  ?PublicId  $pluginId  The payment plugin its payments are refunded through; null where they are not refunded here.
     * @param  list<PaymentsSettingsChoice>  $choices  Each installed payment plugin, in name order.
     */
    public function __construct(
        public string $name,
        public ?PublicId $pluginId,
        public array $choices,
    ) {}
}
