<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\People\Households;
use App\Contracts\People\PersonRecords;
use App\Contracts\People\PersonRelationships;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\FieldsShownByRole;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\PathPersons;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\RoleReachedRecord;
use App\Contracts\Permissions\TellsOfPerson;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Permissions\PersonHoldings;
use App\Support\Permissions\ToldClasses;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The one permission function (docs/design.md PRM-11, PRM-14, PRM-15, SEC-10, SEC-11, API-24): "may this
 * caller do this, to this record?", answered from the person's roles, their relationship to the record,
 * and the credential they came with. Laravel's gate hands every question to it (see the permissions
 * part's service provider); nothing else answers one.
 *
 * - A person's roles give what {@see RoleHoldings} says: a level in each area and the permissions apart,
 *   the most of all their roles (PRM-4). They count only for a token whose scope carries roles: a
 *   personal token carries none (API-18, API-24), so the same person may do less with one. They count
 *   only while the role's powers are live ({@see RolePowers}, SEC-21); where only a role would have
 *   given a permission and its powers are not live, the answer is `secondFactorNeeded`.
 * - A relationship to the record gives what the permission's catalogue row names (PRM-15), read from
 *   the people part's records when asked ({@see PersonRelationships}): own, payer, another adult of the
 *   household, a person on it not known to be an adult, a guardian of a person under 18 and that
 *   person to their guardian, which end on the eighteenth birthday by themselves. A household is the
 *   account of the people on it: it is reached as payer or as another adult of it, and as one's own by
 *   each person on it, so a person under 18 on it reads who is on it and who pays (D187), while what
 *   else the account holds is reached only through payer and another adult. A guardian of one of its
 *   people who is not on it does not reach it. A record of one person ({@see RecordOfPerson}) is
 *   reached through the relationship to that person; a record given to roles ({@see RoleReachedRecord})
 *   through holding one of them (`queueRole`). A record that tells something of a person
 *   ({@see TellsOfPerson}), such as a queue's item about them, is reached only by a caller who may see
 *   all it tells on that person, and is otherwise not found (R106). A token whose scope reaches nobody else (a personal
 *   token, API-18) reaches through `own` alone: a household only as the own account of its payer or
 *   of one of its adults, and no other person's record through it.
 * - A key that calls alone holds what it was given ({@see KeyPermissions}), never a permission the
 *   catalogue marks for a person only (PRM-14). A key that comes beside a person's token calls for that
 *   person, who is asked about.
 * - Age, in this phase, takes away through the relationships alone: a guardian's reach and another
 *   adult's view of a household's account follow from recorded dates of birth (AGE-7, PRM-15). It gives
 *   and takes nothing at the level of the account (AGE-3, PRM-9). The age lines of devices, areas and
 *   courses, and an exception to one for one person (PRM-10, PRM-13), come with those records in a
 *   later phase, and are answered here then.
 *
 * Nothing is allowed by default (PRM-1): a permission no role, relationship or key gives is refused.
 *
 * Each yes that a role gives stamps when that holding was last used ({@see RoleUses}, PRM-8), at most
 * once an hour for a holding; the stamp is written beside the answer and never read by it. Asking which
 * classes of a person's fields a caller may see is not a use and stamps nothing: a role is stamped for
 * showing fields only once the answer writer says a field of another person's record left in an answer
 * by a class the role gave ({@see FieldsShownByRole}).
 */
final readonly class PermissionFunction implements FieldsShownByRole, PathPersons, PermissionAnswer, VisibleClassesOfMany
{
    /**
     * @param  PersonRecords  $people  Finds the caller's person and the person whose fields are asked about.
     * @param  PersonRelationships  $relationships  The relationships of PRM-15 between two people.
     * @param  Households  $households  A household's people.
     * @param  RoleHoldings  $holdings  What a person's roles give now.
     * @param  HoldingsMemo  $memo  Keeps a caller's holdings for that caller's life.
     * @param  KeyPermissions  $keys  What a key was given.
     * @param  RolePowers  $powers  Whether a role's powers are live for a caller.
     * @param  RoleUses  $uses  Stamps a holding each time its role allows something.
     */
    public function __construct(
        private PersonRecords $people,
        private PersonRelationships $relationships,
        private Households $households,
        private RoleHoldings $holdings,
        private HoldingsMemo $memo,
        private KeyPermissions $keys,
        private RolePowers $powers,
        private RoleUses $uses,
    ) {}

    /**
     * Whether the caller may use an operation that requires the permission, before any record is named.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission $permission): true|Refusal
    {
        if ($caller->personId === null) {
            return $this->keyHolds($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
        }
        $held = $this->held($caller);
        $byRole = $held->gives($permission);
        if ($byRole && $this->powers->areLive($caller)) {
            $this->uses->stamp($caller->personId, $held->rolesGiving($permission));

            return true;
        }
        $relationships = $permission->relationships();
        if (array_diff(array_map(static fn (Relationship $relationship): string => $relationship->value, $relationships), [Relationship::QueueRole->value]) !== []) {
            return true;
        }
        if (in_array(Relationship::QueueRole, $relationships, true) && $held->roles !== []) {
            return $this->powers->areLive($caller) ? true : self::secondFactorNeeded($permission);
        }
        if ($byRole) {
            return self::secondFactorNeeded($permission);
        }

        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller holds the permission for one record. Where no relationship reaches it and only
     * the caller's roles would have given it, were their powers live, the answer is that the second
     * factor is needed, never that the record is not there.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        $reached = $this->reach($caller, $permission, $record);
        if ($reached !== true || ! $record instanceof TellsOfPerson) {
            return $reached;
        }
        $person = $record->toldOf();

        return $person === null || ToldClasses::allSeen($record->tells(), $this->visibleClasses($caller, $person)) ? true : StandardRefusals::notFound();
    }

    /**
     * Whether the caller reaches one record by the permission, before what it tells of a person is asked.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     */
    private function reach(Caller $caller, Permission $permission, object $record): true|Refusal
    {
        $everyRecord = $this->holdsForEveryRecord($caller, $permission);
        if ($everyRecord === true) {
            return true;
        }
        $through = $permission->relationships();
        if ($caller->personId === null || $through === []) {
            return $everyRecord->code === RefusalCode::SecondFactorNeeded ? $everyRecord : StandardRefusals::notFound();
        }

        $reached = array_intersect(self::values(self::withinScope($caller, $this->relationshipsTo($caller, $caller->personId, $record))), self::values($through));
        if (in_array(Relationship::QueueRole->value, $reached, true)) {
            $this->uses->stamp($caller->personId, $this->sharedRoles($caller, $record));
        }
        if ($reached !== []) {
            return true;
        }
        $byQueueRole = in_array(Relationship::QueueRole, $through, true) && $this->sharedRoles($caller, $record) !== [];

        return $everyRecord->code === RefusalCode::SecondFactorNeeded || $byQueueRole ? self::secondFactorNeeded($permission) : StandardRefusals::notFound();
    }

    /**
     * The visibility classes of one person's fields that the caller may see: those whose permission the
     * caller holds for everyone, and those a relationship to the person shows.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return $this->classesSeen($caller, $personId, false);
    }

    /**
     * The visibility classes of one person's fields the caller would see were their role's powers live:
     * the step for records asks it where the answer is that the second factor is needed, so a caller
     * whose roles would not show the person either is answered as for an id that names nobody (R129).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClassesWithPowersLive(Caller $caller, PublicId $personId): array
    {
        return $this->classesSeen($caller, $personId, true);
    }

    /**
     * The person a record a path names is about: the person, or the person a record of one person
     * belongs to.
     *
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function personOf(object $record): ?PublicId
    {
        $person = match (true) {
            $record instanceof Person => $record,
            $record instanceof RecordOfPerson => Person::query()->whereKey($record->personKey())->first(),
            default => null,
        };

        return $person?->publicId();
    }

    /**
     * The classes of one person's fields the caller sees, or would see were their role's powers live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @param  bool  $asIfLive  Whether a role whose powers are not live counts.
     * @return list<VisibilityClass>
     */
    private function classesSeen(Caller $caller, PublicId $personId, bool $asIfLive): array
    {
        $visible = [];
        $toPerson = null;
        foreach (VisibilityClass::cases() as $class) {
            $held = $this->holdsUnstamped($caller, $class->seenWith());
            if ($held === true || ($asIfLive && $held->code === RefusalCode::SecondFactorNeeded)) {
                $visible[] = $class;

                continue;
            }
            if ($caller->personId === null) {
                continue;
            }
            if ($toPerson === null) {
                $subject = $this->people->find($personId->value);
                $toPerson = $subject === null ? [] : self::values(self::withinScope($caller, $this->relationships->between($caller->personId, $subject)));
            }
            if (array_intersect(self::values($class->seenThrough()), $toPerson) !== []) {
                $visible[] = $class;
            }
        }

        return $visible;
    }

    /**
     * The classes each of many people's fields are seen in by the caller, as {@see visibleClasses()}
     * answers for one, with the relationships to them all read at once.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    #[\Override]
    public function visibleClassesOfMany(Caller $caller, array $people): array
    {
        $everyone = [];
        foreach (VisibilityClass::cases() as $class) {
            $everyone[$class->value] = $this->holdsUnstamped($caller, $class->seenWith()) === true;
        }
        $through = $caller->personId === null || ! in_array(false, $everyone, true) ? [] : $this->relationships->betweenMany($caller->personId, $people);
        $answers = [];
        foreach ($people as $person) {
            $toPerson = self::values(self::withinScope($caller, $through[$person->id] ?? []));
            $visible = [];
            foreach (VisibilityClass::cases() as $class) {
                if ($everyone[$class->value] || array_intersect(self::values($class->seenThrough()), $toPerson) !== []) {
                    $visible[] = $class;
                }
            }
            $answers[$person->public_id] = $visible;
        }

        return $answers;
    }

    /**
     * Whether the caller holds the permission for every record, by a live role or a key's grant, and not
     * only through a relationship: the question of a list that names no record in its path, such as
     * every role or every holding.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecord(Caller $caller, Permission $permission): true|Refusal
    {
        $answer = $this->holdsUnstamped($caller, $permission);
        if ($answer === true && $caller->personId !== null) {
            $this->uses->stamp($caller->personId, $this->held($caller)->rolesGiving($permission));
        }

        return $answer;
    }

    /**
     * Stamp the roles that gave the classes of another person's fields an answer carried: each class
     * the caller holds for everyone by a live role. A field shown through a relationship or a key's grant
     * stamps nothing, nor does one of the caller's own.
     *
     * @param  Caller  $caller  Who was answered.
     * @param  PublicId  $personId  Whose fields they were.
     * @param  list<VisibilityClass>  $classes  The classes of the fields written.
     */
    #[\Override]
    public function shown(Caller $caller, PublicId $personId, array $classes): void
    {
        $own = $caller->personId;
        if ($own === null || $own->equals($personId) || $classes === [] || ! $this->powers->areLive($caller)) {
            return;
        }
        $held = $this->held($caller);
        $roles = [];
        foreach ($classes as $class) {
            if ($held->gives($class->seenWith())) {
                foreach ($held->rolesGiving($class->seenWith()) as $role) {
                    $roles[$role->id] = $role;
                }
            }
        }
        if ($roles !== []) {
            $this->uses->stamp($own, array_values($roles));
        }
    }

    /**
     * Whether the caller holds the permission for every record, as {@see holdsForEveryRecord()}
     * answers, without stamping a role as used.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function holdsUnstamped(Caller $caller, Permission $permission): true|Refusal
    {
        if ($caller->personId === null) {
            return $this->keyHolds($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
        }
        $held = $this->held($caller);
        if (! $held->gives($permission)) {
            return StandardRefusals::permissionMissing($permission);
        }
        if (! $this->powers->areLive($caller)) {
            return self::secondFactorNeeded($permission);
        }

        return true;
    }

    /**
     * What the caller's roles give, live or not: nothing for a token whose scope carries no roles.
     *
     * @param  Caller  $caller  A caller with a person's token.
     */
    private function held(Caller $caller): PersonHoldings
    {
        $carriesRoles = array_filter($caller->scopes, static fn (TokenScope $scope): bool => $scope->carriesRoles()) !== [];
        $personId = $caller->personId;
        if (! $carriesRoles || $personId === null) {
            return PersonHoldings::none();
        }

        return $this->memo->remember($caller, function () use ($personId): PersonHoldings {
            $person = $this->people->find($personId->value);

            return $person === null ? PersonHoldings::none() : $this->holdings->of($person->id);
        });
    }

    /**
     * Whether a key calling alone holds the permission: given to it, and not for a person only.
     *
     * @param  Caller  $caller  A caller with no person.
     * @param  Permission  $permission  The permission.
     */
    private function keyHolds(Caller $caller, Permission $permission): bool
    {
        if ($caller->integrationKeyId === null || $permission->personOnly()) {
            return false;
        }

        return in_array($permission, $this->keys->heldBy($caller->integrationKeyId), true);
    }

    /**
     * The relationships between the caller's person and a record. A membership that covers a household is
     * the household's account, so the caller's relationships to it are theirs to the household's present
     * payer, and not to the holder it was made with: after a change of payer only the new payer holds it
     * as their own, and the other adults reach it as adults of the household (PRM-15, MEM-2, R207).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The caller's person.
     * @param  object  $record  The record.
     * @return list<Relationship>
     */
    private function relationshipsTo(Caller $caller, PublicId $personId, object $record): array
    {
        $found = [];
        if ($record instanceof Person) {
            $found = $this->relationships->between($personId, $record);
        } elseif ($record instanceof Household) {
            $found = $this->relationshipsToHousehold($personId, $record, self::reachesOthers($caller));
        } elseif ($record instanceof Membership && $record->household_id !== null) {
            $household = Household::query()->whereKey($record->household_id)->first();
            $found = $household === null ? [] : $this->relationships->between($personId, $this->households->payer($household));
        } elseif ($record instanceof RecordOfPerson) {
            $subject = Person::query()->whereKey($record->personKey())->first();
            $found = $subject === null ? [] : $this->relationships->between($personId, $subject);
        }
        if ($this->sharedRoles($caller, $record) !== [] && $this->powers->areLive($caller)) {
            $found[] = Relationship::QueueRole;
        }

        return $found;
    }

    /**
     * The relationships between the caller's person and a household: another adult of it, as the caller
     * holds that to its other people; payer where the caller is its payer, whoever else is on it, so a
     * payer alone in it still adds the first person; and `own` where the caller is one of its people,
     * which the people part answers as a household relationship to the others or as being its payer. A
     * guardian's reach to one of its people reaches nothing of it. A credential that reaches nobody
     * else reaches it as its payer's own account alone.
     *
     * @param  PublicId  $personId  The caller's person.
     * @param  Household  $household  The household.
     * @param  bool  $reachesOthers  Whether the caller's credential reaches other people's records.
     * @return list<Relationship>
     */
    private function relationshipsToHousehold(PublicId $personId, Household $household, bool $reachesOthers): array
    {
        $found = [];
        $isMember = false;
        $onAccount = false;
        foreach ($this->households->people($household) as $member) {
            if ($member->public_id === $personId->value) {
                $isMember = true;

                continue;
            }
            foreach ($this->relationships->between($personId, $member) as $relationship) {
                if (in_array($relationship, [Relationship::Payer, Relationship::HouseholdAdult], true)) {
                    $found[] = $relationship;
                }
                $onAccount = $onAccount || $relationship === Relationship::HouseholdUnder18;
            }
        }
        $isPayer = $this->households->payer($household)->public_id === $personId->value;
        if ($isPayer && ! in_array(Relationship::Payer, $found, true)) {
            $found[] = Relationship::Payer;
        }
        if ($isMember && (($reachesOthers && ($found !== [] || $onAccount)) || $isPayer)) {
            $found[] = Relationship::Own;
        }

        return $found;
    }

    /**
     * The relationships a caller's credential lets count: all of them, or `own` alone for a token whose
     * scope reaches nobody else.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Relationship>  $relationships  The relationships on record.
     * @return list<Relationship>
     */
    private static function withinScope(Caller $caller, array $relationships): array
    {
        if (self::reachesOthers($caller)) {
            return $relationships;
        }

        return array_values(array_filter($relationships, static fn (Relationship $relationship): bool => $relationship === Relationship::Own));
    }

    /**
     * Whether the caller's credential reaches other people's records: a key alone, or a token one of
     * whose scopes does.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private static function reachesOthers(Caller $caller): bool
    {
        return $caller->scopes === [] || array_filter($caller->scopes, static fn (TokenScope $scope): bool => $scope->reachesOthers()) !== [];
    }

    /**
     * The caller's roles that a record given to roles names.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     * @return list<Role>
     */
    private function sharedRoles(Caller $caller, object $record): array
    {
        if (! $record instanceof RoleReachedRecord) {
            return [];
        }

        return array_values(array_filter($this->held($caller)->roles, static fn (Role $role): bool => in_array($role->id, $record->roleKeys(), true)));
    }

    /**
     * The answer to a caller whose roles would give the permission but whose role's powers are not live
     * in this session (SEC-21).
     *
     * @param  Permission  $permission  The permission.
     */
    private static function secondFactorNeeded(Permission $permission): Refusal
    {
        return new Refusal(RefusalCode::SecondFactorNeeded, 'Give your second factor to use this role, or set one up on the security page if you have none.', "Only a role gives {$permission->value} here, and the role's powers are not live in this session.");
    }

    /**
     * The values of some relationships or classes, for comparing.
     *
     * @param  list<\BackedEnum>  $cases  The cases.
     * @return list<string>
     */
    private static function values(array $cases): array
    {
        return array_values(array_unique(array_map(static fn (\BackedEnum $case): string => (string) $case->value, $cases)));
    }
}
