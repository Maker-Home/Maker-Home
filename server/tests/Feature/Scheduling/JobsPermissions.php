<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Scheduling\ScheduledJob;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\JobQueue\QueueItem;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\GrantsEachKey;
use Tests\Support\Permissions\GrantsOneKey;

/**
 * The permission function for the jobs tag's tests: the test says which permissions a person or a key holds, and which
 * scheduled jobs and tasks a person reaches, and anything not said is refused.
 *
 * It answers the questions the record step asks without stamping a use by the same rules, for a test that binds it in
 * place of the permission function's, shows no field of a person, and refuses the permissions that schedule and remove
 * a job to a caller with no person, whatever the test gave the key.
 */
final class JobsPermissions implements Authorizer, GrantsOneKey
{
    use GrantsEachKey;

    /** @var array<string, list<Permission>> A person's or a key's public id to what it holds. */
    private array $granted = [];

    /** @var array<string, list<string>> A person's public id to the ids of the records they reach. */
    private array $authorized = [];

    /** @var list<Permission> The permissions this fake refuses to a caller with no person. */
    private const array PERSON_ONLY = [Permission::SystemScheduledJobCreate, Permission::SystemScheduledJobDelete];

    /**
     * Give a person or a key a permission.
     *
     * @param  PublicId  $holderId  The person's or the key's id.
     * @param  Permission  ...$permissions  The permissions.
     */
    public function grant(PublicId $holderId, Permission ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->granted[$holderId->value][] = $permission;
        }
    }

    /**
     * Let a person reach a scheduled job or a task.
     *
     * @param  PublicId  $personId  The person.
     * @param  string  $recordId  The record's id.
     */
    public function authorize(PublicId $personId, string $recordId): void
    {
        $this->authorized[$personId->value][] = $recordId;
    }

    /**
     * Whether the caller holds the permission: the person's, for a token, otherwise the key's.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        if ($caller->personId === null && in_array($permission, self::PERSON_ONLY, true)) {
            return StandardRefusals::permissionMissing($permission);
        }
        $holder = $caller->personId->value ?? $caller->integrationKeyId->value ?? '';

        return in_array($permission, $this->granted[$holder] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * The record question, as the permission function answers it: yes, or refused at the records, as for a record not reached.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->isAuthorized($caller, $permission, $record) ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Whether the caller reaches the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    private function isAuthorized(Caller $caller, Permission $permission, object $record): bool
    {
        $id = match (true) {
            $record instanceof ScheduledJob => $record->public_id,
            $record instanceof QueueItem => $record->details->id,
            default => null,
        };

        return $id !== null && in_array($id, $this->authorized[$caller->personId->value ?? ''] ?? [], true);
    }

    /**
     * The every-record question, as the permission function answers it: yes, or the permission is missing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->isGrantedEverywhere($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller was given the permission, as this fake gives every permission it holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function isGrantedEverywhere(Caller $caller, Permission $permission): bool
    {
        return $this->checkOperation($caller, $permission) === true;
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
