<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Contracts\Permissions\LimitedRecord;
use App\Enums\Catalogue\HoldingLimitKind;
use App\Enums\Catalogue\Permission;

/**
 * The limit a holding of a role carries (docs/design.md PRM-5): a kind of record and one record of that
 * kind, by its public id. A limited holding gives each permission of its role that may be limited to that
 * kind ({@see Permission::mayBeLimitedTo()}) only on that record and what is under it, which the record
 * answers ({@see LimitedRecord}), and nothing else of its role: it never counts as the role held.
 */
final readonly class HoldingLimit
{
    /**
     * @param  HoldingLimitKind  $kind  The kind of record.
     * @param  string  $recordId  The record's public id.
     */
    public function __construct(
        public HoldingLimitKind $kind,
        public string $recordId,
    ) {}

    /**
     * Whether the limit limits a permission: one that may be limited to its kind.
     *
     * @param  Permission  $permission  The permission.
     */
    public function limits(Permission $permission): bool
    {
        return in_array($this->kind, $permission->mayBeLimitedTo(), true);
    }

    /**
     * Whether two limits are the same: one kind and one record.
     *
     * @param  ?self  $other  The other; null for none.
     */
    public function equals(?self $other): bool
    {
        return $other !== null && $other->key() === $this->key();
    }

    /**
     * The limit as one string, the same for two limits exactly when they are the same: the kind and the
     * record's id, which holds no space.
     */
    public function key(): string
    {
        return $this->kind->value.' '.$this->recordId;
    }
}
