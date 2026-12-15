<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\PeopleAuthorization;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Sessions\PracticeIds;
use Illuminate\Database\Eloquent\Model;

/**
 * The permission function as the answer writer asks it of the practice session's records (docs/design.md
 * EVT-48), for a caller given the practice session ({@see PracticeAuthorization}): a record of the practice session is
 * reached by a permission that the relationship `instructor`, or `programInstructor` for its program, gives, as a
 * class the caller teaches is; a made-up person of it is seen as a student is, by name and profile; and every
 * other question is the permission function's own. So a field an instructor of a real class is shown is shown
 * on the practice session, and no other. It answers the writing of an answer alone, and is never the guard of an
 * act, which the steps of the layer and {@see PracticeAuthorization} are.
 */
final readonly class PracticePermissions implements Authorizer, PeopleAuthorization, RecordAuthorization
{
    /**
     * @param  Authorizer  $permissions  The permission function.
     * @param  PeopleAuthorization  $people  The permission function's reach over many people.
     * @param  RecordAuthorization  $records  The permission function's answers that stamp no use.
     */
    public function __construct(
        private Authorizer $permissions,
        private PeopleAuthorization $people,
        private RecordAuthorization $records,
    ) {}

    /**
     * Whether the caller holds a permission for the operation, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  The permissions, any one of which is enough.
     */
    #[\Override]
    public function checkOperation(Caller $caller, Permission ...$permissions): true|Refusal
    {
        return $this->permissions->checkOperation($caller, ...$permissions);
    }

    /**
     * Whether the caller holds a permission for a record: for a record of the practice session, whether its instructor does; for any other, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        return self::ofPractice($record) ? self::checkGranted($permission) : $this->permissions->checkRecord($caller, $permission, $record);
    }

    /**
     * Whether the caller holds a permission for every record, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->permissions->checkAllRecords($caller, $permission);
    }

    /**
     * The classes of a person's fields the caller sees: a made-up person of the practice session's profile, as a student's; any other as the permission function answers.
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
     * The people the caller holds a permission for: every made-up person of the practice session, and the rest as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $every  The every-record key.
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the row keys of those held.
     */
    #[\Override]
    public function listAuthorizedPeopleUnstamped(Caller $caller, Permission $every, array $people): array
    {
        $made = array_filter($people, static fn (Person $person): bool => PracticeIds::is((string) $person->public_id));
        $real = array_values(array_filter($people, static fn (Person $person): bool => ! PracticeIds::is((string) $person->public_id)));
        $held = $real === [] ? [] : $this->people->listAuthorizedPeopleUnstamped($caller, $every, $real);
        foreach ($made as $person) {
            $held[(int) $person->id] = true;
        }

        return $held;
    }

    /**
     * The relationships through which the caller reaches a record: `instructor` to a record of the practice session where it gives the permission; any other as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     * @return list<Relationship>
     */
    #[\Override]
    public function listGrantingRelationships(Caller $caller, Permission|array $permission, object $record): array
    {
        if (self::ofPractice($record)) {
            return self::checkGranted($permission) === true ? [Relationship::Instructor] : [];
        }

        return $this->records->listGrantingRelationships($caller, $permission, $record);
    }

    /**
     * Whether the caller holds a permission for a record, stamping no use: for a record of the practice session, whether its instructor does.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordUnstamped(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        if (self::ofPractice($record)) {
            return self::checkGranted($permission);
        }

        return $this->records->checkRecordUnstamped($caller, $permission, $record);
    }

    /**
     * Whether the caller holds a permission for every record, stamping no use, as the permission function answers.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecordsUnstamped(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->records->checkAllRecordsUnstamped($caller, $permission);
    }

    /**
     * Whether a key reaches a record only as the key of hardware pointed at it: never a record of the practice session, which no hardware is pointed at.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function isPointedAt(Caller $caller, Permission $permission, object $record): bool
    {
        return ! self::ofPractice($record) && $this->records->isPointedAt($caller, $permission, $record);
    }

    /**
     * Whether a record is one of the practice session's, made in memory: its id is a practice id.
     *
     * @param  object  $record  The record.
     */
    private static function ofPractice(object $record): bool
    {
        $id = $record instanceof Model ? $record->getAttribute('public_id') : null;

        return is_string($id) && PracticeIds::is($id);
    }

    /**
     * Whether the instructor of the practice session holds a permission, or one of an every-record key and its
     * mine twin, for its records.
     *
     * @param  Permission|list<Permission>  $permission  The permission, or the keys.
     */
    private static function checkGranted(Permission|array $permission): true|Refusal
    {
        $asked = is_array($permission) ? $permission : [$permission];
        foreach ($asked as $one) {
            if (PracticeAuthorization::isGrantedByRelationship($one)) {
                return true;
            }
        }

        return StandardRefusals::permissionMissing($asked[0]);
    }
}
