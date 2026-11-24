<?php

declare(strict_types=1);

namespace Tests\Support\InstructorApplications;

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
 * The real permission function, but for one permission an operation asks after the layer's own step,
 * which it answers as missing for every caller: for a test that an operation asks it, where no role can
 * give the permission it guards without giving that one too, since both stand at one level of one area.
 */
final readonly class WithholdingPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  PermissionAnswer  $inner  The real function.
     * @param  Permission  $withheld  The permission answered as missing.
     */
    public function __construct(private PermissionAnswer $inner, private Permission $withheld) {}

    /**
     * The real answer, but missing for the permission withheld.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $permission === $this->withheld ? StandardRefusals::permissionMissing($permission) : $this->inner->forOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->inner->forRecord($caller, $permission, $record);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->holdsForEveryRecord($caller, $permission);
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
