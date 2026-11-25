<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * A permission function for tests whose records are people: any caller may use any operation, and reaches
 * a person's record only where it is their own, so another person is refused at the records. It shows every class of
 * the caller's own person and none of anyone else's.
 */
final class OwnPersonPermissionAnswer implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * Yes, for every operation.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * Yes for the caller's own person; refused at the records for anyone and anything else.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $record instanceof Person && $caller->personId !== null && $record->public_id === $caller->personId->value ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Yes, for every permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return true;
    }

    /**
     * Every class of the caller's own person; none of anyone else's.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $caller->personId !== null && $caller->personId->equals($personId) ? VisibilityClass::cases() : [];
    }
}
