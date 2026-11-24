<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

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
 * The permission function for the backups part's tests: the test says which permissions a person holds.
 * Anything not said is refused, no record is reached and no field of a person is shown.
 */
final class BackupsPermissions implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** @var array<string, list<Permission>> A person's id to what they hold. */
    private array $held = [];

    /**
     * Give a person a permission.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  $permission  The permission.
     */
    public function hold(PublicId $personId, Permission $permission): void
    {
        $this->held[$personId->value][] = $permission;
    }

    /**
     * Whether the caller's person holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->held[$caller->personId->value ?? ''] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * The record question, as the permission function answers it: yes, or the record is not found.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->reaches($caller, $permission, $record) ? true : StandardRefusals::notFound();
    }

    /**
     * No record is reached: the part's operation names none.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record.
     */
    private function reaches(Caller $caller, Permission $permission, object $record): bool
    {
        return false;
    }

    /**
     * The every-record question, as the permission function answers it: yes, or the permission is missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->holdsEverywhere($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller was given the permission, as this fake gives every permission it holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function holdsEverywhere(Caller $caller, Permission $permission): bool
    {
        return $this->forOperation($caller, $permission) === true;
    }

    /**
     * No field of a person is shown.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [];
    }
}
