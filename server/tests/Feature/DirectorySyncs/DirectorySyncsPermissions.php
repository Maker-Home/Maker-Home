<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\DirectorySyncs\DirectorySync;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Feature\Notifications\NotificationsPermissions;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The permission function for the channels part's tests: the notifications part's, under which an
 * directory sync is anyone's who passed the operation's permission, as the real function has a record
 * that is no person's.
 */
final readonly class DirectorySyncsPermissions implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /**
     * @param  NotificationsPermissions  $permissions  What each person holds, as the test says.
     */
    public function __construct(private NotificationsPermissions $permissions) {}

    /**
     * Whether the caller's person holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function operationAnswer(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->permissions->forOperation($caller, $permission);
    }

    /**
     * The record question: a directory sync is reached by whoever holds the operation's permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $record instanceof DirectorySync ? $this->permissions->forOperation($caller, $permission) : $this->permissions->forRecord($caller, $permission, $record);
    }

    /**
     * The every-record question.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->permissions->holdsForEveryRecord($caller, $permission);
    }

    /**
     * The classes of a person's fields the caller sees.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->permissions->visibleClasses($caller, $personId);
    }
}
