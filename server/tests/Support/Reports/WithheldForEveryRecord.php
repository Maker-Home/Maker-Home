<?php

declare(strict_types=1);

namespace Tests\Support\Reports;

use App\Contracts\PermissionAnswer;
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
final readonly class WithheldForEveryRecord implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  PermissionAnswer  $inner  The real function.
     * @param  list<Permission>  $withheld  The permissions no caller holds for every record.
     */
    public function __construct(private PermissionAnswer $inner, private array $withheld) {}

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->forOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->inner->forRecord($caller, $permission, $record);
    }

    /**
     * Missing for a permission withheld; otherwise the real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->withheld, true) ? StandardRefusals::permissionMissing($permission) : $this->inner->holdsForEveryRecord($caller, $permission);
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
