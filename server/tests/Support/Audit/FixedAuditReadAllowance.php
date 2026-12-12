<?php

declare(strict_types=1);

namespace Tests\Support\Audit;

use App\Contracts\AuditReadAllowance;
use App\Enums\Catalogue\VisibilityClass;

/**
 * An allowance that is the same for every person and class: a caller who may see every field of every
 * person, or none.
 */
final readonly class FixedAuditReadAllowance implements AuditReadAllowance
{
    /**
     * @param  bool  $sensitiveValues  Whether the caller may see kept-apart values.
     */
    public function __construct(private bool $sensitiveValues) {}

    /**
     * The same answer for every person and class.
     *
     * @param  string  $personId  The person.
     * @param  VisibilityClass  $class  The class.
     */
    #[\Override]
    public function canSee(string $personId, VisibilityClass $class): bool
    {
        return $this->sensitiveValues;
    }
}
