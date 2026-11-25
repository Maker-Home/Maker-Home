<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SettingDeclaration;
use Tests\Support\Permissions\AnswersEachKey;
use Tests\Support\Permissions\AnswersOneKey;

/**
 * The permission function for the settings and system parts' tests: the test says which permissions a
 * person holds and which settings they reach.
 * Anything not said is refused, and no field of a person is shown unless the test says which.
 */
final class SystemPermissions implements AnswersOneKey, PermissionAnswer
{
    use AnswersEachKey;

    /** @var array<string, list<Permission>> A person's id to what they hold. */
    private array $held = [];

    /** @var array<string, list<string>> A person's id to the records they reach, as `setting:<name>`. */
    private array $reached = [];

    /** @var list<array{Permission, string}> Each record question asked: the permission and the record. */
    public array $asked = [];

    /** @var array<string, list<VisibilityClass>> A caller's and a person's ids, as `<caller>:<person>`, to the classes shown. */
    private array $seen = [];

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
     * Let a caller see some classes of one person's fields.
     *
     * @param  PublicId  $callerId  The caller's person.
     * @param  PublicId  $personId  Whose fields.
     * @param  VisibilityClass  ...$classes  The classes.
     */
    public function see(PublicId $callerId, PublicId $personId, VisibilityClass ...$classes): void
    {
        $this->seen[$callerId->value.':'.$personId->value] = array_values($classes);
    }

    /**
     * Let a person reach a setting.
     *
     * @param  PublicId  $personId  The person.
     * @param  string  $name  The setting's name.
     */
    public function reachSetting(PublicId $personId, string $name): void
    {
        $this->reached[$personId->value][] = 'setting:'.$name;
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
     * The record question, as the permission function answers it: yes, or the refusal at the records.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function recordAnswer(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        return $this->reaches($caller, $permission, $record) ? true : StandardRefusals::recordRefused($permission);
    }

    /**
     * Whether the caller reaches the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  A setting, or any other record asked about.
     */
    private function reaches(Caller $caller, Permission $permission, object $record): bool
    {
        $key = match (true) {
            $record instanceof SettingDeclaration => 'setting:'.$record->name,
            default => 'other:'.$record::class,
        };
        $this->asked[] = [$permission, $key];

        return in_array($key, $this->reached[$caller->personId->value ?? ''] ?? [], true);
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
     * The classes the test let the caller see of the person's fields; none unless it said.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->seen[($caller->personId->value ?? '').':'.$personId->value] ?? [];
    }
}
