<?php

declare(strict_types=1);

namespace App\Services\Events\Practice;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\PeopleReach;
use App\Contracts\Permissions\RecordReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Events\PracticeIds;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;

/**
 * The permission function as the answer writer asks it of the practice class's records (docs/design.md
 * EVT-48), for a caller given the practice class ({@see PracticeReach}): a record of the practice class is
 * reached by a permission that the relationship `instructor`, or `courseInstructor` for its course, gives, as a
 * class the caller teaches is; a made-up person of it is seen as a student is, by name and profile; and every
 * other question is the permission function's own. So a field an instructor of a real class is shown is shown
 * on the practice class, and no other. It answers the writing of an answer alone, and is never the guard of an
 * act, which the steps of the layer and {@see PracticeReach} are.
 */
final readonly class PracticePermissions implements PeopleReach, PermissionAnswer, RecordReach
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  PeopleReach  $people  The permission function's reach over many people.
     * @param  RecordReach  $records  The permission function's answers that stamp no use.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private PeopleReach $people,
        private RecordReach $records,
    ) {}

    /**
     * Whether the caller holds a permission for the operation, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  The permissions, any one of which is enough.
     */
    #[\Override]
    public function forOperation(Caller $caller, Permission ...$permissions): true|Refusal
    {
        return $this->permissions->forOperation($caller, ...$permissions);
    }

    /**
     * Whether the caller holds a permission for a record: for a record of the practice class, whether its instructor does; for any other, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function forRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        return self::ofPractice($record) ? self::gives($permission) : $this->permissions->forRecord($caller, $permission, $record);
    }

    /**
     * Whether the caller holds a permission for every record, as the permission function answers.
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
     * The classes of a person's fields the caller sees: a made-up person of the practice class's profile, as a student's; any other as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClasses(Caller $caller, PublicId $personId): array
    {
        return PracticeIds::is($personId->value) ? [VisibilityClass::Profile] : $this->permissions->visibleClasses($caller, $personId);
    }

    /**
     * The people the caller holds a permission for: every made-up person of the practice class, and the rest as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $every  The every-record key.
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the row keys of those held.
     */
    #[\Override]
    public function heldForPeopleUnstamped(Caller $caller, Permission $every, array $people): array
    {
        $made = array_filter($people, static fn (Person $person): bool => PracticeIds::is((string) $person->public_id));
        $real = array_values(array_filter($people, static fn (Person $person): bool => ! PracticeIds::is((string) $person->public_id)));
        $held = $real === [] ? [] : $this->people->heldForPeopleUnstamped($caller, $every, $real);
        foreach ($made as $person) {
            $held[(int) $person->id] = true;
        }

        return $held;
    }

    /**
     * The relationships through which the caller reaches a record: `instructor` to a record of the practice class where it gives the permission; any other as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     * @return list<Relationship>
     */
    #[\Override]
    public function reachedThrough(Caller $caller, Permission|array $permission, object $record): array
    {
        if (self::ofPractice($record)) {
            return self::gives($permission) === true ? [Relationship::Instructor] : [];
        }

        return $this->records->reachedThrough($caller, $permission, $record);
    }

    /**
     * Whether the caller holds a permission for a record, stamping no use: for a record of the practice class, whether its instructor does.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function forRecordUnstamped(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        if (self::ofPractice($record)) {
            return self::gives($permission);
        }

        return $this->records->forRecordUnstamped($caller, $permission, $record);
    }

    /**
     * Whether the caller holds a permission for every record, stamping no use, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function holdsForEveryRecordUnstamped(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->records->holdsForEveryRecordUnstamped($caller, $permission);
    }

    /**
     * Whether a key reaches a record only as the key of hardware pointed at it: never a record of the practice class, which no hardware is pointed at.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function pointedAt(Caller $caller, Permission $permission, object $record): bool
    {
        return ! self::ofPractice($record) && $this->records->pointedAt($caller, $permission, $record);
    }

    /**
     * Whether a record is one of the practice class's, made in memory: its id is a practice id.
     *
     * @param  object  $record  The record.
     */
    private static function ofPractice(object $record): bool
    {
        $id = $record instanceof Model ? $record->getAttribute('public_id') : null;

        return is_string($id) && PracticeIds::is($id);
    }

    /**
     * Whether the instructor of the practice class holds a permission, or one of an every-record key and its
     * mine twin, for its records.
     *
     * @param  Permission|list<Permission>  $permission  The permission, or the keys.
     */
    private static function gives(Permission|array $permission): true|Refusal
    {
        $asked = is_array($permission) ? $permission : [$permission];
        foreach ($asked as $one) {
            if (PracticeReach::gives($one)) {
                return true;
            }
        }

        return StandardRefusals::permissionMissing($asked[0]);
    }
}
