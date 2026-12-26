<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Enums\Catalogue\HoldingLimitType;
use App\Support\Contract\Example;
use App\Support\Permissions\GrantLimit;

/**
 * The one record a holding of a role is limited to (PRM-5): its type and its id. The
 * permissions of the role that may be limited to that type are given on that record and what is under it,
 * and nowhere else.
 */
#[Example(['type' => 'mailingList', 'recordId' => 'Vc9hM4pQ'])]
final readonly class RoleGrantLimit
{
    /**
     * @param  HoldingLimitType  $type  The type of record.
     * @param  string  $recordId  The record's id.
     */
    public function __construct(
        public HoldingLimitType $type,
        public string $recordId,
    ) {}

    /**
     * The answer for a limit.
     *
     * @param  GrantLimit  $limit  The limit.
     */
    public static function of(GrantLimit $limit): self
    {
        return new self($limit->type, $limit->recordId);
    }
}
