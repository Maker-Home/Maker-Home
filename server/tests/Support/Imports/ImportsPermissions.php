<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Imports\ImportRunRecord;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The permission function for the imports part's tests: the test says which permissions a person holds,
 * or a key that calls alone, by its id, and which people they reach. Every run is reached by whoever passed the operation's permission, as a
 * role over the whole system gives it; a person only when the test says so. Anything not said is
 * refused.
 */
final class ImportsPermissions implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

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
     * @param  string  ...$peopleIds  The public ids of the people they reach.
     */
    public function authorize(PublicId $personId, string ...$peopleIds): void
    {
        foreach ($peopleIds as $id) {
            $this->authorized[$personId->value][] = $id;
        }
    }

    /**
     * Whether the caller's person holds the permission, or the key that calls alone, held by its id.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->granted[$caller->personId->value ?? $caller->integrationKeyId->value ?? ''] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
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
     * Whether the caller reaches the record: any run, any plugin, and the people the test named.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    private function isAuthorized(Caller $caller, Permission $permission, object $record): bool
    {
        return $record instanceof ImportRunRecord || $record instanceof InstalledPlugin
            || ($record instanceof Person && in_array($record->public_id, $this->authorized[$caller->personId->value ?? $caller->integrationKeyId->value ?? ''] ?? [], true));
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
     * The name and account fields of everyone.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return [VisibilityClass::Account];
    }
}
