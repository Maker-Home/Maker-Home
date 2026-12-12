<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The permission function for tests: the test says which permissions a person holds, which records each
 * person reaches, and which visibility classes they see of whom. Anything not said is refused.
 */
final class ScriptedAuthorizer implements AnswersOneKey, Authorizer
{
    use AnswersEachKey;

    /** @var array<string, list<Permission>> Person id to the permissions held. */
    private array $granted = [];

    /** @var array<string, list<string>> Person id to the ids of the records reached. */
    private array $authorized = [];

    /** @var array<string, list<VisibilityClass>> "caller person id|subject person id" to the classes seen. */
    private array $visible = [];

    /**
     * Give a person a permission.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  $permission  The permission.
     */
    public function grant(PublicId $personId, Permission $permission): void
    {
        $this->granted[$personId->value][] = $permission;
    }

    /**
     * Let a person reach a record.
     *
     * @param  PublicId  $personId  The person.
     * @param  PublicId  $recordId  The record's id.
     */
    public function authorize(PublicId $personId, PublicId $recordId): void
    {
        $this->authorized[$personId->value][] = $recordId->value;
    }

    /**
     * Let a person see classes of another's fields.
     *
     * @param  PublicId  $personId  The caller.
     * @param  PublicId  $subjectId  Whose fields.
     * @param  VisibilityClass  ...$classes  The classes.
     */
    public function see(PublicId $personId, PublicId $subjectId, VisibilityClass ...$classes): void
    {
        $this->visible[$personId->value.'|'.$subjectId->value] = array_values($classes);
    }

    /**
     * Whether the caller holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        $personId = $caller->personId->value ?? '';

        return in_array($permission, $this->granted[$personId] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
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
     * Whether the caller reaches the record, which in tests carries a public `id`.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record.
     */
    private function isAuthorized(Caller $caller, Permission $permission, object $record): bool
    {
        $recordId = property_exists($record, 'id') && $record->id instanceof PublicId ? $record->id->value : null;

        return in_array($recordId, $this->authorized[$caller->personId->value ?? ''] ?? [], true);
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
     * The classes the caller sees of a person.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->visible[($caller->personId->value ?? '').'|'.$personId->value] ?? [];
    }
}
