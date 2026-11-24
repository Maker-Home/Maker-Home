<?php

declare(strict_types=1);

namespace Tests\Support\Ledger;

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
 * The real permission function, less one permission for a record or one class of what a caller sees of a
 * person: for a test of a gate that a role cannot hold apart from its neighbours, since a role holds the
 * permissions of an area by its level. Every other answer is the real function's.
 */
final readonly class WithholdingPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  PermissionAnswer  $inner  The real permission function.
     * @param  ?Permission  $permission  The permission refused for any record; null for none.
     * @param  ?VisibilityClass  $class  The class left out of what the caller sees of anyone; null for none.
     */
    public function __construct(
        private PermissionAnswer $inner,
        private ?Permission $permission = null,
        private ?VisibilityClass $class = null,
    ) {}

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->forOperation($caller, $permission);
    }

    /**
     * Refused for the permission withheld; the real answer otherwise.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        if ($permission === $this->permission) {
            return StandardRefusals::permissionMissing($permission);
        }

        return $this->inner->forRecord($caller, $permission, $record);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->holdsForEveryRecord($caller, $permission);
    }

    /**
     * The real answer, less the class withheld.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return array_values(array_filter($this->inner->visibleClasses($caller, $personId), fn (VisibilityClass $seen): bool => $seen !== $this->class));
    }
}
