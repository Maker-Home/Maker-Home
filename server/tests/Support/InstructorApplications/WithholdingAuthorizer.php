<?php

declare(strict_types=1);

namespace Tests\Support\InstructorApplications;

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
 * The real permission function, but for one permission an operation asks after the layer's own step,
 * which it answers as missing for every caller: for a test that an operation asks it, where no role can
 * give the permission it guards without giving that one too, since both stand at one level of one area.
 */
final readonly class WithholdingAuthorizer implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

    /**
     * @param  Authorizer  $inner  The real function.
     * @param  Permission  $withheld  The permission answered as missing.
     */
    public function __construct(private Authorizer $inner, private Permission $withheld) {}

    /**
     * The real answer, but missing for the permission withheld.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return $permission === $this->withheld ? StandardRefusals::permissionMissing($permission) : $this->inner->checkOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->inner->checkRecord($caller, $permission, $record);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->checkAllRecords($caller, $permission);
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
