<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The permission function for the memberships part's tests: the test says which permissions a person
 * holds, which records they reach beyond their own, and whose fields they see. A person reaches their own
 * record and the memberships they hold, as the relationship own gives them, and the records the test names; a plan is anyone's who passed the operation's permission.
 * Anything not said is refused, and a person sees the name and account fields of themselves, of the
 * people the test names, and of everyone once the test says so.
 */
final class MembershipsPermissions implements PermissionAnswer
{
    /** @var array<string, list<Permission>> A person's id to what they hold. */
    private array $held = [];

    /** @var array<string, list<string>> A person's id to the public ids of the records they reach. */
    private array $reached = [];

    /** @var list<string> The people who see everyone's fields. */
    private array $seeingEveryone = [];

    /**
     * Give a person permissions.
     *
     * @param  PublicId  $personId  The person.
     * @param  Permission  ...$permissions  The permissions.
     */
    public function hold(PublicId $personId, Permission ...$permissions): void
    {
        foreach ($permissions as $permission) {
            $this->held[$personId->value][] = $permission;
        }
    }

    /**
     * Let a person reach records, and see the fields of a person among them.
     *
     * @param  PublicId  $personId  The person.
     * @param  string  ...$recordIds  The public ids of the records.
     */
    public function reach(PublicId $personId, string ...$recordIds): void
    {
        foreach ($recordIds as $recordId) {
            $this->reached[$personId->value][] = $recordId;
        }
    }

    /**
     * Let a person see the fields of everyone.
     *
     * @param  PublicId  $personId  The person.
     */
    public function seeEveryone(PublicId $personId): void
    {
        $this->seeingEveryone[] = $personId->value;
    }

    /**
     * Whether the caller's person holds the permission.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission $permission): true|Refusal
    {
        return in_array($permission, $this->held[$caller->personId->value ?? ''] ?? [], true) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller reaches the record: a plan always, their own person, and what the test named.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What is required.
     * @param  object  $record  The record the path named.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission $permission, object $record): bool
    {
        if ($record instanceof Plan) {
            return true;
        }
        if (! $record instanceof Person && ! $record instanceof Membership) {
            return false;
        }
        $callerId = $caller->personId->value ?? '';
        $recordId = $record->public_id;
        $ownerId = $record instanceof Person ? $recordId : (string) (new Person)->newQuery()->whereKey($record->person_id)->value('public_id');

        return $ownerId === $callerId || in_array($recordId, $this->reached[$callerId] ?? [], true);
    }

    /**
     * Whether the caller was given the permission, as this fake gives every permission it holds.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): bool
    {
        return $this->forOperation($caller, $permission) === true;
    }

    /**
     * The name and account fields of themselves, of the people named and of everyone once said.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  Whose fields.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        $callerId = $caller->personId->value ?? '';
        $sees = $callerId === $personId->value || in_array($callerId, $this->seeingEveryone, true) || in_array($personId->value, $this->reached[$callerId] ?? [], true);

        return $sees ? [VisibilityClass::Name, VisibilityClass::Account] : [];
    }
}
