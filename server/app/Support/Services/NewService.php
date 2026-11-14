<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Enums\Services\ServiceTakenBy;

/**
 * The facts of an extra service to be made (docs/design.md SVC-1, SVC-3, PAY-67).
 */
final readonly class NewService
{
    /**
     * @param  string  $name  What it is called.
     * @param  list<ServiceTermPrice>  $terms  The terms it is offered on, at most one of each length.
     * @param  bool  $numbered  Whether it hands out numbered units, so that it is limited to them.
     * @param  ServiceTakenBy  $takenBy  Who may take it.
     * @param  int  $gracePeriodSeconds  How long past the last paid day a holding of it is in grace.
     * @param  ?string  $taxClassKey  The key of the tax class its lines are set apart in; null for the class
     *                                of its kind of line.
     * @param  bool  $offered  Whether it may be taken once it is made.
     */
    public function __construct(
        public string $name,
        public array $terms,
        public bool $numbered,
        public ServiceTakenBy $takenBy,
        public int $gracePeriodSeconds,
        public ?string $taxClassKey,
        public bool $offered,
    ) {}
}
