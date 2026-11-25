<?php

declare(strict_types=1);

namespace Tests\Support\Api;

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
 * A permission function that lets any caller use any operation, and reaches either every record or none:
 * reaching, every record is reached, every permission held for every record and every field of anyone
 * seen; not reaching, every record is refused at the records, nothing is held for every record and nothing is seen. An
 * operation that asks of each record it answers then answers all it holds, or none.
 */
final readonly class AllOrNoRecordsPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  bool  $reaches  Whether every record is reached, or none.
     */
    public function __construct(private bool $reaches) {}

    /**
     * Yes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * Yes, or refused at the records.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->reaches ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Yes, or the permission is missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->reaches ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Every class, or none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->reaches ? VisibilityClass::cases() : [];
    }
}
