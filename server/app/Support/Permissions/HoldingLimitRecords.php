<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use Closure;

/**
 * The records a holding can be limited to, by type (docs/design.md PRM-5): the part that owns the type
 * registers, from its own service provider, whether a public id names one of its records, so a limit is
 * given only on a record that is there. A type nobody registered can be given on no record, and `mh seams
 * waiting` names it.
 */
final class HoldingLimitRecords
{
    /** @var array<string, Closure(string): bool> */
    private array $entries = [];

    /**
     * Register whether a public id names a record of a type.
     *
     * @param  HoldingLimitType  $type  The type.
     * @param  Closure(string): bool  $exists  Whether a public id names one of its records.
     *
     * @throws \LogicException When the type is registered already: one part owns each.
     */
    public function add(HoldingLimitType $type, Closure $exists): void
    {
        if (isset($this->entries[$type->value])) {
            throw new \LogicException("The records of the type {$type->value} are registered already.");
        }
        $this->entries[$type->value] = $exists;
    }

    /**
     * Whether some part answers for the type.
     *
     * @param  HoldingLimitType  $type  The type.
     */
    public function isOwned(HoldingLimitType $type): bool
    {
        return isset($this->entries[$type->value]);
    }

    /**
     * Whether a limit names a record that is there: never for a type nobody registered.
     *
     * @param  HoldingLimit  $limit  The limit.
     */
    public function exists(HoldingLimit $limit): bool
    {
        $exists = $this->entries[$limit->type->value] ?? null;

        return $exists !== null && $exists($limit->recordId);
    }
}
