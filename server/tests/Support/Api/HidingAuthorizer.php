<?php

declare(strict_types=1);

namespace Tests\Support\Api;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\BatchVisibility;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\Permissions\PersonReads;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use Tests\Support\Permissions\GrantsEachKey;
use Tests\Support\Permissions\GrantsOneKey;

/**
 * The real permission function, with classes of some people's fields hidden from every caller: for a test
 * of a caller who may do something to a person and may not see what an answer would need of them, which
 * the catalogue's levels never give together today. A person hidden with no class named is one no caller
 * reads: the permission to view people, and its mine twin, reach every other person and not them, as for a
 * caller without that permission or a relationship. Every other question is the real function's answer.
 * It answers for many people at once as it answers for each, so a test that hides a class binds it as
 * both contracts.
 */
final class HidingAuthorizer implements Authorizer, BatchVisibility, GrantsOneKey
{
    use GrantsEachKey;

    /** @var array<string, list<VisibilityClass>> A person's id to the classes hidden of them. */
    private array $hidden = [];

    /** @var array<string, true> The people no caller reads, by id. */
    private array $unreached = [];

    /**
     * @param  Authorizer  $inner  The real permission function.
     */
    public function __construct(private readonly Authorizer $inner) {}

    /**
     * Hide classes of a person's fields from every caller.
     *
     * @param  PublicId  $personId  The person.
     * @param  VisibilityClass  ...$classes  The classes hidden.
     */
    public function hide(PublicId $personId, VisibilityClass ...$classes): void
    {
        if ($classes === []) {
            $this->unreached[$personId->value] = true;
        }
        $this->hidden[$personId->value] = array_values([...$this->hidden[$personId->value] ?? [], ...$classes]);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->inner->checkOperation($caller, $permission);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordKey(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        if ($record instanceof Person && isset($this->unreached[$record->public_id]) && in_array($permission, PersonReads::KEYS, true)) {
            return StandardRefusals::permissionMissing(Permission::MembersPersonView);
        }

        return $this->inner->checkRecord($caller, $permission, $record);
    }

    /**
     * The real answer.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        if ($this->unreached !== [] && $permission === Permission::MembersPersonView) {
            return StandardRefusals::permissionMissing($permission);
        }

        return $this->inner->checkAllRecords($caller, $permission);
    }

    /**
     * The real answer, without the classes hidden of the person.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        $hidden = $this->hidden[$personId->value] ?? [];

        return array_values(array_filter($this->inner->visibleClasses($caller, $personId), static fn (VisibilityClass $class): bool => ! in_array($class, $hidden, true)));
    }

    /**
     * The answer for each person, as {@see visibleClasses()} gives it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    #[\Override]
    public function listVisibleClasses(Caller $caller, array $people): array
    {
        $answers = [];
        foreach ($people as $person) {
            $answers[$person->public_id] = $this->visibleClasses($caller, $person->publicId());
        }

        return $answers;
    }

    /**
     * The answer for each person known by their id, as {@see visibleClasses()} gives it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<PublicId>  $personIds  The people's public ids.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    #[\Override]
    public function listVisibleClassesOfIds(Caller $caller, array $personIds): array
    {
        $answers = [];
        foreach ($personIds as $personId) {
            $answers[$personId->value] = $this->visibleClasses($caller, $personId);
        }

        return $answers;
    }
}
