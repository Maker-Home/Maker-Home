<?php

declare(strict_types=1);

namespace Tests\Support\Search;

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
 * The real permission function, but for one caller, who is answered as not seeing everyone's contact
 * details (docs/design.md API-5): an admin who may list people and sees their names, as no role of the
 * levels can give alone yet. Every other answer is the real one.
 */
final readonly class ContactDetailsHidden implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  PermissionAnswer  $real  The real permission function.
     * @param  PublicId  $personId  The caller who does not see everyone's contact details.
     */
    public function __construct(
        private PermissionAnswer $real,
        private PublicId $personId,
    ) {}

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->real->forOperation($caller, $permission);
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
        return $this->real->forRecord($caller, $permission, $record);
    }

    /**
     * The real answer, but that the one caller does not see everyone's contact details.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is asked.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        if ($permission === VisibilityClass::Profile->seenWith() && $caller->personId?->value === $this->personId->value) {
            return StandardRefusals::permissionMissing($permission);
        }

        return $this->real->holdsForEveryRecord($caller, $permission);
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
        return $this->real->visibleClasses($caller, $personId);
    }
}
