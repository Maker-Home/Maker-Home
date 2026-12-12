<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Permissions\LimitedAuthorization;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;

/**
 * The reach of limited holdings as the permission function answers it, but for some permissions, which
 * the caller is answered as holding nowhere: a caller the catalogue's levels do not make, for a test of
 * what an answer holds back by each permission alone.
 */
final readonly class WithheldAuthorization implements LimitedAuthorization
{
    /**
     * @param  LimitedAuthorization  $inner  The permission function's answer.
     * @param  list<Permission>  $withheld  The permissions held nowhere.
     */
    public function __construct(
        private LimitedAuthorization $inner,
        private array $withheld,
    ) {}

    /**
     * No record for a permission withheld; the permission function's answer for any other.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  HoldingLimitType  $type  The type of record the limits name.
     * @return ?list<string>
     */
    #[\Override]
    public function listLimitedRecordIds(Caller $caller, Permission $permission, HoldingLimitType $type): ?array
    {
        return in_array($permission, $this->withheld, true) ? [] : $this->inner->listLimitedRecordIds($caller, $permission, $type);
    }
}
