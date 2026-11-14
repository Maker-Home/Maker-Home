<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Enums\Services\ServiceTakenBy;

/**
 * A change to an extra service (docs/design.md SVC-1, SVC-3): each fact given is set and each left null is
 * kept, but for the tax class, which is set where it is sent, null putting the service's lines back in
 * the class of their kind. Whether it hands out numbered units is never changed.
 */
final readonly class ServiceChange
{
    /**
     * @param  ?string  $name  A new name; null to keep it.
     * @param  ?list<ServiceTermPrice>  $terms  The terms it is offered on from now, every other term taken
     *                                          off; null to keep them.
     * @param  ?ServiceTakenBy  $takenBy  Who may take it; null to keep it.
     * @param  ?int  $gracePeriodSeconds  Its grace; null to keep it.
     * @param  bool  $setsTaxClass  Whether the tax class is set.
     * @param  ?string  $taxClassKey  The key of the class its lines are set apart in, where it is set; null
     *                                for the class of its kind of line.
     * @param  ?bool  $offered  Whether it may be taken; null to keep it.
     */
    public function __construct(
        public ?string $name = null,
        public ?array $terms = null,
        public ?ServiceTakenBy $takenBy = null,
        public ?int $gracePeriodSeconds = null,
        public bool $setsTaxClass = false,
        public ?string $taxClassKey = null,
        public ?bool $offered = null,
    ) {}
}
