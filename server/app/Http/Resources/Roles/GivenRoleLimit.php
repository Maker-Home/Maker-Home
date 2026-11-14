<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\HoldingLimitKind;
use App\Support\Permissions\HoldingLimit;

/**
 * The one record a holding of a role is limited to (docs/design.md PRM-5): its kind and its id. The
 * permissions of the role that may be limited to that kind are given on that record and what is under it,
 * and nowhere else.
 */
final readonly class GivenRoleLimit
{
    /**
     * @param  HoldingLimitKind  $kind  The kind of record.
     * @param  string  $recordId  The record's id.
     */
    public function __construct(
        public HoldingLimitKind $kind,
        public string $recordId,
    ) {}

    /**
     * The answer for a limit.
     *
     * @param  HoldingLimit  $limit  The limit.
     */
    public static function of(HoldingLimit $limit): self
    {
        return new self($limit->kind, $limit->recordId);
    }
}
