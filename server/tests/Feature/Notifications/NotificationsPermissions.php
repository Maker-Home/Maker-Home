<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\NotificationGroup;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\PersonNotification;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\GrantsEachKey;
use Tests\Support\Permissions\GrantsOneKey;

/**
 * The permission function for the notifications part's tests: the test says which permissions a person
 * holds and which people they reach beyond themselves, and a key that calls alone is held to the same
 * by its own id. A notification of the catalogue, a group of them and a plugin are
 * anyone's who passed the operation's permission; a person is their own and the test's named ones, and so
 * is a notification as that person has it. A
 * person sees every field of themselves and of the people they reach, and nothing of anyone else.
 */
final class NotificationsPermissions implements Authorizer, GrantsOneKey
{
    use GrantsEachKey;

    /** @var array<string, list<Permission>> A person's id to what they hold. */
    private array $granted = [];

    /** @var array<string, list<string>> A person's id to the public ids of the people they reach. */
    private array $authorized = [];

    /**
     * Give a person permissions.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  ...$permissions  The permissions.
     */
    public function grant(PublicId $personId, Permission ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->granted[$personId->value][] = $permission;
        }
    }

    /**
     * Let a person reach other people.
     *
     * @param  PublicId  $personId  The person.
     * @param  string  ...$personIds  The public ids of the people.
     */
    public function authorize(PublicId $personId, string ...$personIds): void
    {
        foreach ($personIds as $authorized) {
            $this->authorized[$personId->value][] = $authorized;
        }
    }

    /**
     * Whether the caller's person holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->granted[($caller->personId ?? $caller->integrationKeyId)->value ?? ''] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * The record question, as the permission function answers it: yes, or the refusal at the records.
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
        if ($record instanceof NotificationEntry || $record instanceof NotificationGroup || $record instanceof InstalledPlugin) {
            return true;
        }
        $callerId = ($caller->personId ?? $caller->integrationKeyId)->value ?? '';
        if ($record instanceof PersonNotification) {
            $record = $record->person;
        }

        return $record instanceof Person && ($record->public_id === $callerId || in_array($record->public_id, $this->authorized[$callerId] ?? [], true));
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
     * Every field of themselves and of the people they reach.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        $callerId = ($caller->personId ?? $caller->integrationKeyId)->value ?? '';

        return $callerId === $personId->value || in_array($personId->value, $this->authorized[$callerId] ?? [], true) ? VisibilityClass::cases() : [];
    }
}
