<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\HoldingLimitKind;
use Closure;

/**
 * The records a holding can be limited to, by kind (docs/design.md PRM-5): the part that owns the kind
 * registers, from its own service provider, whether a public id names one of its records, so a limit is
 * given only on a record that is there. A kind nobody registered can be given on no record, and `mh seams
 * waiting` names it.
 */
final class HoldingLimitRecords
{
    /** @var array<string, Closure(string): bool> */
    private array $entries = [];

    /**
     * Register whether a public id names a record of a kind.
     *
     * @param  HoldingLimitKind  $kind  The kind.
     * @param  Closure(string): bool  $exists  Whether a public id names one of its records.
     *
     * @throws \LogicException When the kind is registered already: one part owns each.
     */
    public function add(HoldingLimitKind $kind, Closure $exists): void
    {
        if (isset($this->entries[$kind->value])) {
            throw new \LogicException("The records of the kind {$kind->value} are registered already.");
        }
        $this->entries[$kind->value] = $exists;
    }

    /**
     * Whether some part answers for the kind.
     *
     * @param  HoldingLimitKind  $kind  The kind.
     */
    public function isOwned(HoldingLimitKind $kind): bool
    {
        return isset($this->entries[$kind->value]);
    }

    /**
     * Whether a limit names a record that is there: never for a kind nobody registered.
     *
     * @param  HoldingLimit  $limit  The limit.
     */
    public function exists(HoldingLimit $limit): bool
    {
        $exists = $this->entries[$limit->kind->value] ?? null;

        return $exists !== null && $exists($limit->recordId);
    }
}
