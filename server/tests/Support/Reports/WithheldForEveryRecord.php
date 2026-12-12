<?php

declare(strict_types=1);

namespace Tests\Support\Reports;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The real permission function, but for some permissions held for every record, which it answers as
 * missing for every caller: for a test of a caller who holds one permission for everyone and not another,
 * where the catalogue's levels give both together. Every other question is the real function's answer.
 */
final readonly class WithheldForEveryRecord implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

    /**
     * @param  Authorizer  $inner  The real function.
     * @param  list<Permission>  $withheld  The permissions no caller holds for every record.
     */
    public function __construct(private Authorizer $inner, private array $withheld) {}

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->checkOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->inner->checkRecord($caller, $permission, $record);
    }

    /**
     * Missing for a permission withheld; otherwise the real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->withheld, true) ? StandardRefusals::permissionMissing($permission) : $this->inner->checkAllRecords($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->inner->visibleClasses($caller, $personId);
    }
}
