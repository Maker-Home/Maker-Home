<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceHoldings;

use App\Http\Resources\Services\ServiceUnit;

/**
 * A unit of an extra service with who holds it, as the API gives it (docs/design.md SVC-12): what answers
 * "whose tote is this?". The unit; the holding that holds it, which names its holder, given only to a
 * caller who may see that holder's account and null for any other or where no holding holds it; and
 * whether it is paid, that is held by a holding paid through today.
 */
final readonly class ServiceUnitHolding
{
    /**
     * @param  ServiceUnit  $unit  The unit.
     * @param  ?ServiceHolding  $holding  The holding that holds it; null where none does, or the caller may not be given it.
     * @param  bool  $paid  Whether it is held by a holding paid through today.
     */
    public function __construct(
        public ServiceUnit $unit,
        public ?ServiceHolding $holding,
        public bool $paid,
    ) {}
}
