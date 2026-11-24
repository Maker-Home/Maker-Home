<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty;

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
 * The real permission function, but that it answers that no key holds one permission: for a test that
 * the first-party step asks the permission function whether the key holds the mark, and takes its word,
 * which no key on file can be made to lose today. Every other question is the real function's answer.
 */
final readonly class WithholdingPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  PermissionAnswer  $inner  The real permission function.
     * @param  Permission  $withheld  The permission no key holds.
     */
    public function __construct(
        private PermissionAnswer $inner,
        private Permission $withheld,
    ) {}

    /**
     * The real answer, but a refusal for the permission withheld when a key alone asks.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        if ($permission === $this->withheld && ! $caller->hasToken() && $caller->integrationKeyId !== null) {
            return StandardRefusals::permissionMissing($permission);
        }

        return $this->inner->forOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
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
     * @param  Permission  $permission  What the operation requires.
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
