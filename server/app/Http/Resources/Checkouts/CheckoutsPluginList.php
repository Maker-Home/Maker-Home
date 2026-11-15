<?php

declare(strict_types=1);

namespace App\Http\Resources\Checkouts;

/**
 * The payment plugins on offer for a checkout, in the order they are offered (docs/design.md PAY-4, D137).
 * They are few, so they come whole, in one answer.
 */
final readonly class CheckoutsPluginList
{
    /**
     * @param  list<CheckoutsPlugin>  $items  The plugins, the one offered first first.
     */
    public function __construct(
        public array $items,
    ) {}
}
