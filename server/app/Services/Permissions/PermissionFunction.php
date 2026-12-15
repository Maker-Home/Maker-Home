<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRelationships;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\AudienceRecord;
use App\Contracts\Permissions\AudienceWhileRenewableRecord;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\CertificationGrantSources;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Contracts\Permissions\FieldsShownByRole;
use App\Contracts\Permissions\InstructedProgramRecord;
use App\Contracts\Permissions\InstructedRecord;
use App\Contracts\Permissions\KeyOperationAuthorization;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\LimitedAuthorization;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Permissions\ListAuthorization;
use App\Contracts\Permissions\PathPersonIds;
use App\Contracts\Permissions\PeopleAuthorization;
use App\Contracts\Permissions\PersonDisclosure;
use App\Contracts\Permissions\PointedHardwareRecord;
use App\Contracts\Permissions\ProgramFieldDecider;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Permissions\RecordPaidByPerson;
use App\Contracts\Permissions\RecordRegisteredByPerson;
use App\Contracts\Permissions\RoleAuthorizedRecord;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\ScopedRecord;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Contracts\Permissions\SharedRecord;
use App\Contracts\Permissions\StatusPermissions;
use App\Contracts\Permissions\StudentAuthorization;
use App\Contracts\Permissions\TaughtRecords;
use App\Contracts\Programs\ProgramFieldLists;
use App\Contracts\Programs\ProgramStudents;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\Teaching;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Enums\Permissions\BuiltInHolder;
use App\Enums\Permissions\InstructorAuthorization;
use App\Enums\Programs\InstructorEditableField;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipInvitation;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\Permissions\Role;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Audit\RequestAuthorization;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Notifications\RecordNames;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\GrantRef;
use App\Support\Permissions\KeyGrant;
use App\Support\Permissions\LimitedGrant;
use App\Support\Permissions\PersonGrants;
use App\Support\Permissions\ProgramFieldAccess;
use App\Support\Permissions\RecordsUnderSubjects;
use App\Support\Permissions\ToldClasses;
use App\Support\Programs\EditableFieldItem;
use App\Support\Programs\StudentSet;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The one permission function (docs/design.md PRM-11, PRM-14, PRM-15, SEC-10, SEC-11, API-24): "may this
 * caller do this, to this record?", answered from the person's roles and the certifications of theirs that
 * count now, their relationship to the record, and the credential they came with. Laravel's gate hands every question to it (see the permissions
 * part's service provider); nothing else answers one.
 *
 * - A person's roles and certifications give what {@see RoleGrantReader} says: the permissions each holds,
 *   one by one, all their sources together, a role or a certification (PRM-1, PRM-4). A source is
 *   read through one path, and every rule below holds for a certification's permissions as for a role's.
 *   They count only for a token whose scope carries roles, a personal token among them, since it carries
 *   everything (API-18, API-24). They count only while the role's powers are live ({@see RolePowers},
 *   SEC-2, SEC-21); where only a role or a certification would have given a permission and its powers are
 *   not live, the answer is `secondFactorNeeded`.
 * - A person who holds the global admin permission holds every permission a role can give, at every
 *   record, since a role that carries it gives them all (D295). That
 *   is the one place the rule is written: it reaches this function through {@see RoleGrantReader}, as any
 *   role's grants do, so the second factor, a token's scope, a holding's limit and every refusal that is
 *   not a missing permission apply to it as to any other role.
 * - A relationship to the record gives what the permission's catalogue row names (PRM-15), read from
 *   the people part's records when asked ({@see PersonRelationships}): own, payer, another adult of the
 *   household, a person on it under 18, a guardian of a person under 18 and that
 *   person to their guardian, which end on the eighteenth birthday by themselves. A household is the
 *   account of the people on it: it is reached as payer or as another adult of it, and as one's own by
 *   each person on it, so a person under 18 on it reads who is on it and who pays (D187), while what
 *   else the account holds is reached only through payer and another adult. A guardian of one of its
 *   people who is not on it does not reach it. A record of one person ({@see RecordOfPerson}) is
 *   reached through the relationship to that person; a record given to roles ({@see RoleAuthorizedRecord})
 *   through holding one of them (`taskListRole`). A record that tells something of a person
 *   ({@see PersonDisclosure}), such as a task list's item about them, is reached only by a caller who may see
 *   all it tells on that person (R106), and is otherwise refused at the records naming what they do not see. A record its maker shares
 *   ({@see SharedRecord}), such as a saved view, is reached as one person's record all the same; a caller
 *   who does not reach it but holds the permission it is shared with for every record, as a list of
 *   such records asks it, is refused with the shared record's own words, since it is no secret to them, and anyone
 *   else is refused at the records. A token whose scope reaches nobody else reaches through `own` alone: a
 *   household only as the own account of its payer or of one of its adults, and no other person's record
 *   through it. A personal token reaches as its person does (API-18).
 * - A holding that carries a limit (PRM-5), a role's limited holding or a certification whose permissions
 *   reach its area or its program, gives each permission of its source that may be limited to the limit's
 *   type only on a record under that limit ({@see LimitedRecord}), never for every record, and only while
 *   the role's powers are live, and nothing else of its source: it never counts as the role held, so a
 *   record given to the role is not reached through it, and a certification never does. The record is asked once with every
 *   limit the caller holds the permission under, so two limits together can cover it; a record no limit
 *   covers is refused at the records, as an id of no record is.
 * - A permission marked as held in good standing (DIR-2) is held by every person whose standing is good
 *   or in grace now ({@see MembershipStatuses}), with a token that carries the person's roles, a personal
 *   token's among them: never by a key alone or a link's. It needs no role, and so no second factor.
 * - `audience` reaches a record that is for a set of people ({@see AudienceRecord}) for a caller in the
 *   set ({@see PeopleSets}); a caller outside it is refused with `audienceExcludes`, which names the set,
 *   since such a record is not a person's and its being there is no secret (CNT-2). A record for every
 *   person signed in, as a program for everyone is (EVT-17), is reached by every caller with a person, since
 *   it asks nothing of whom the person is; a record for a set is never reached by a token whose scope
 *   reaches nobody else.
 * - `instructor` reaches a record of a session the caller teaches ({@see InstructedRecord}), and nothing of
 *   another event, another session of the same program included (EVT-11). Who teaches it is read each time,
 *   so a person taken off a class reaches it no more at once. It holds only while the caller's roles'
 *   powers are live and with a token that carries their roles, a personal token's among them (SEC-2); while the
 *   powers are not live the answer is `secondFactorNeeded`.
 * - `programInstructor` reaches a program ({@see InstructedProgramRecord}) whose list of instructors the caller
 *   is on ({@see ProgramInstructorList}), and nothing of another program or of a session of it (EVT-11,
 *   CERT-11). Who is on the list is read each time, so a person taken off it, or whose holding ended,
 *   reaches it no more at once. It holds as `instructor` holds: only while the roles' powers are live and
 *   with a token that carries the person's roles; while they are not live the answer is
 *   `secondFactorNeeded`.
 * - `student` reaches a person who is a student of the caller's person through a program, as the programs
 *   part answers it ({@see ProgramStudents}) and nothing else does: registered for a session of it the caller
 *   teaches now, or a member in good standing who has not completed a program whose roster scope says so and
 *   on whose list of instructors the caller is (EVT-1). It shows their name and nothing else of their
 *   classes, and reaches only the list of people and the read of a person. It holds as `instructor`
 *   holds: only while the roles' powers are live and with a token that reaches other people, a personal
 *   token's among them; while they are not live the answer is `secondFactorNeeded`.
 * - A program's fields (`members.programField.edit`) are given only within a program: held within one, it
 *   reaches the holder's students through that program, while the holder is on its list of instructors,
 *   and only the fields that program lists, as {@see getProgramFieldAccess()} answers, the one decider every use asks.
 *   The private photo's own set, `members.privatePhoto.edit`, is given by it for one person, a student
 *   whose program lists the photo, and nothing else of a role's permissions is. Held with no program limit,
 *   or by a key, it gives nothing. Whoever sets a field a program may list for every person by that
 *   field's own set (`members.dateOfBirth.edit`, `members.person.edit`, `members.privatePhoto.edit`), a key
 *   among them, reaches every person by it, and a program's list then gives them the items whose own set
 *   they hold, as {@see getSettableAccess()} answers: nobody sets through a program what they could not set
 *   without it, their own record and a key's maker's included. A set through the program by such a field
 *   notes the program and stamps that set's holdings ({@see getTakenAccess()}).
 * - A yes given through a holding limited to a program, and a person read as the caller's student, note the
 *   program ({@see RequestAuthorization}), and every change the request then writes names it.
 * - `agreementManager` reaches a record that must be signed ({@see AgreementManagedRecord}), a document that is
 *   an agreement, for a caller who holds the permission to manage agreements for every record, a key's grant
 *   among them, and for nobody else: the permission given through it, held by a role or a key, gives nothing
 *   there, and is refused naming the permission to manage agreements, or the second factor where only the
 *   roles' powers are missing (CNT-7, AGR-1). Any other record is reached by the permission held for every
 *   record, as though no relationship gave it, and the operation's own step lets past only a caller who holds
 *   the one or the other.
 * - `certificationSteward` reaches a record its certifications' stewards write ({@see CertificationStewardedRecord}),
 *   a document that goes with certifications, need not be signed and is not in the menu, for a caller who holds
 *   the permission to manage certifications for every one of them, as this function answers it for each, a
 *   role's limited holding or a certification that carries it within its area or its program among them, and so
 *   only while the roles' powers are live (CNT-7, PRM-5). A document that also goes with another area's
 *   certification is the admins' alone. The operation's own step lets past a caller who holds that permission
 *   by any source, so the record is asked; a caller who holds it limited, with powers not live, is asked the
 *   second factor.
 * - `scopeSubject` reaches the one record a link's or a hand-over's token was issued for
 *   ({@see ScopeSubjectResolver}), and a record under it: one that says so ({@see ScopedRecord}), or one the
 *   subject's own part says is ({@see RecordsUnderSubjects}). Such a token reaches nothing else, not even
 *   its person's own records, and with no subject it reaches nothing. Of a person's fields it sees what
 *   the subject's own person sees of their own record, the classes `own` shows, and only of that person:
 *   the subject's person is the subject where it is a person, or the person a record of one person
 *   belongs to; of anyone else, and with no subject, it sees nothing. Which scopes are such is the
 *   catalogue's fact ({@see TokenScope::issuedForOneRecord()}).
 * - A token that names no person, such as a link issued for an address, holds no roles and no key's
 *   grants, even with a key sent beside it: it reaches through `scopeSubject` alone. Whether a token came
 *   is read from the caller's scopes, which a token always carries, and never from whether it names a
 *   person.
 * - A key that calls alone holds what it was given ({@see KeyPermissions}) of the permissions a role can
 *   give, money included: no permission is for a person only (PRM-14). The key of hardware pointed at an
 *   event, a check-in tablet's, holds each permission an instructor of a class holds over it only at the
 *   session its hardware reaches now, its registrations and their check-ins, as an instructor of that one
 *   class reaches them, and for no other record and no path that names none ({@see isPointedAt()}, HW-11);
 *   while it reaches none it holds those nowhere. Every other permission it was given it holds for every
 *   record, as any key does. A key given the global admin
 *   permission holds every permission a role can give, as its maker does (PRM-3, PRM-12), but those of a
 *   fixed shape's own: it never states a caller's address or passes on a sign-in, which only a frontend's
 *   key does (SEC-54). A permission no role gives no key holds. A key that comes beside a person's token calls for that person, who is asked
 *   about.
 * - Age, in this phase, takes away through the relationships alone: a guardian's reach and another
 *   adult's view of a household's account follow from recorded dates of birth (AGE-7, PRM-15). It gives
 *   and takes nothing at the level of the account (AGE-3, PRM-9). The age lines of tools, areas and
 *   programs, and an exception to one for one person (PRM-10, PRM-13), come with those records in a
 *   later phase, and are answered here then.
 *
 * Nothing is allowed by default (PRM-1): a permission no role, certification, relationship or key gives is
 * refused.
 *
 * A record is never answered as not found here (SEC-10): a caller the function does not give a record is
 * refused at the records ({@see StandardRefusals::recordRefused()}), naming the key {@see RecordPermissions}
 * works out from the keys asked and what the caller holds, never from the record, so a record not reached
 * and an id of none are refused alike. The refusals that stand beside it are the second factor where the
 * caller's roles would give the key, those asked of a caller for a record their own relationship or limit
 * reaches (teaching the class, a student, a shared task list role, a record inside the limit), an audience's
 * refusal, and the shared record's own words.
 *
 * Each yes that a role or a certification gives stamps when that holding was last used ({@see GrantUses}, PRM-8), at most
 * once an hour for a holding; the stamp is written beside the answer and never read by it. Asking which
 * classes of a person's fields a caller may see is not a use and stamps nothing: a role is stamped for
 * showing fields only once the answer writer says a field of another person's record left in an answer
 * by a class the role gave ({@see FieldsShownByRole}).
 */
final readonly class PermissionFunction implements Authorizer, BatchVisibility, FieldsShownByRole, KeyOperationAuthorization, LimitedAuthorization, ListAuthorization, PathPersonIds, PeopleAuthorization, ProgramFieldDecider, RecordAuthorization, StatusPermissions, StudentAuthorization, TaughtRecords
{
    /** The words of the refusal to change a record shared with the caller to read, which only its maker changes. */
    private const string SHARED_NOT_CHANGED = 'Only the person who saved this can change it. You can save a copy of your own.';

    /** The keys of the messages about a registration, whose relationship `instructor` has a reach of its own (EVT-46). */

    /** The words of the second factor asked of an instructor to reach the people of the classes they teach. */
    private const string SECOND_FACTOR_FOR_STUDENTS = 'Verify with your second factor to see the people of the classes you teach, or set one up on the security page if you have none.';

    /**
     * @param  PersonRepository  $people  Finds the caller's person and the person whose fields are asked about.
     * @param  PersonRelationships  $relationships  The relationships of PRM-15 between two people.
     * @param  HouseholdRepository  $households  A household's people.
     * @param  RoleGrantReader  $grants  What a person's roles and certifications give now.
     * @param  GrantsMemo  $memo  Keeps a caller's holdings for that caller's life.
     * @param  KeyPermissions  $keys  What a key was given.
     * @param  RolePowers  $powers  Whether a role's powers are live for a caller.
     * @param  GrantUses  $uses  Stamps a holding each time its role or its certification allows something.
     * @param  MembershipStatuses  $statuses  Whether a person is in good standing, for a permission held so.
     * @param  PeopleSets  $sets  Whether a person is in the set a record is for.
     * @param  ScopeSubjectResolver  $subjects  The record a scoped token was issued for.
     * @param  RecordsUnderSubjects  $underSubjects  What a later part says is under one of its subjects.
     * @param  ClockInterface  $clock  The time now, for standing and sets.
     * @param  RecordNames  $names  The name of the plan or role a set names, for a refusal that names the set.
     * @param  Teaching  $teaching  Whether the caller teaches the session a record is, or is under.
     * @param  ProgramInstructorList  $programInstructors  Whether the caller is on the list of instructors of the program a record is.
     * @param  ProgramListsMemo  $programLists  Keeps the programs on whose list a caller's person is for that caller's life.
     * @param  CertificationGrantSources  $certifications  The certification a refusal for a missing permission names, where one would give it.
     * @param  ProgramStudents  $students  Who is a student of the caller's person, for `student` and for a person under a program limit.
     * @param  StudentsMemo  $studentsKept  Keeps who is a student of the caller's person for that caller's life.
     * @param  PeopleMemo  $peopleKept  Keeps the caller's person, and each person a record is about, for that caller's life.
     * @param  ProgramFieldLists  $fieldLists  The fields each program lets its instructors set for its students.
     * @param  RequestAuthorization  $requestAuthorization  Notes the programs the request reached a record through, which its audit entries name.
     * @param  RoleNeeds  $needs  The certification a refusal for a missing permission names, where a role held in date would give it but for what it needs.
     * @param  ActedByCaller  $actors  Who the caller acts as, for the key whose maker's record is its own.
     * @param  ResponsiblePerson  $responsible  The maker of an integration key that calls.
     */
    public function __construct(
        private PersonRepository $people,
        private PersonRelationships $relationships,
        private HouseholdRepository $households,
        private RoleGrantReader $grants,
        private GrantsMemo $memo,
        private KeyPermissions $keys,
        private RolePowers $powers,
        private GrantUses $uses,
        private MembershipStatuses $statuses,
        private PeopleSets $sets,
        private ScopeSubjectResolver $subjects,
        private RecordsUnderSubjects $underSubjects,
        private ClockInterface $clock,
        private RecordNames $names,
        private Teaching $teaching,
        private ProgramInstructorList $programInstructors,
        private ProgramListsMemo $programLists,
        private CertificationGrantSources $certifications,
        private ProgramStudents $students,
        private StudentsMemo $studentsKept,
        private PeopleMemo $peopleKept,
        private ProgramFieldLists $fieldLists,
        private RequestAuthorization $requestAuthorization,
        private RoleNeeds $needs,
        private ActedByCaller $actors,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Whether the caller may use an operation that requires the permission, before any record is named. An
     * operation open to both keys of a resource asks its every-record key and its mine twin, in that order, and
     * a caller passes on either; where neither passes, the refusal is today's, asked over the two together: the
     * second factor where only powers not live would have given either, then the audience's own refusal, and
     * otherwise the missing permission, naming the every-record key.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  ...$permissions  What the operation requires: one key, or the every-record key first
     *                                      and its mine twin.
     */
    #[\Override]
    public function checkOperation(Caller $caller, Permission ...$permissions): true|Refusal
    {
        return self::either(array_map(fn (Permission $permission): \Closure => fn (): true|Refusal => $this->checkOperationKey($caller, $permission), array_values($permissions)), false);
    }

    /**
     * Whether each of some integration keys, calling alone, may use an operation that requires the
     * permission, as {@see checkOperation()} answers for one, with what they hold read for them all at once.
     *
     * @param  list<PublicId>  $integrationKeyIds  The keys' ids.
     * @param  Permission  $permission  What the operation requires.
     * @return list<string> The ids of the keys that may.
     */
    #[\Override]
    public function listAuthorizedKeys(array $integrationKeyIds, Permission $permission): array
    {
        $may = [];
        foreach ($integrationKeyIds === [] ? [] : $this->keys->getGrants($integrationKeyIds) as $keyId => $keyGrant) {
            if (self::keyAloneMay(static fn (): KeyGrant => $keyGrant, $permission)) {
                $may[] = (string) $keyId;
            }
        }

        return $may;
    }

    /**
     * The first yes among the answers of some keys, each asked in turn and none after a yes; where none is yes,
     * the refusal that stands first in the order of the step: the second factor needed, then the audience's
     * own refusal, then the missing permission. Between two refusals of one rank the first stands, but for a
     * record where the later, the mine key's, is the shared record's refusal: it comes before the every-record
     * key's; and before any record, where the later is the second factor asked of an instructor for their
     * students: it comes before the role's own, as it did when one key was asked. Any other refusal of the mine
     * key never stands over the every-record key's, so a refusal never names a key only a relationship gives.
     * For a record, a missing permission is then made once for the keys together ({@see self::atRecords()}), so
     * which key's it was does not matter there.
     *
     * @param  list<\Closure(): (true|Refusal)>  $answers  Each key's answer, the every-record key's first.
     * @param  bool  $forRecord  Whether the answers are for one record.
     *
     * @throws \LogicException When no key is asked.
     */
    private static function either(array $answers, bool $forRecord): true|Refusal
    {
        $ranks = [RefusalCode::SecondFactorNeeded->value => 3, RefusalCode::AudienceExcludes->value => 2, RefusalCode::PermissionMissing->value => 1];
        $refused = null;
        foreach ($answers as $result) {
            $given = $result();
            if ($given === true) {
                return true;
            }
            $rank = $ranks[$given->code->value] ?? 0;
            $was = $refused === null ? -1 : ($ranks[$refused->code->value] ?? 0);
            $later = $forRecord ? self::SHARED_NOT_CHANGED : self::SECOND_FACTOR_FOR_STUDENTS;
            if ($rank > $was || ($rank === $was && $given->message === $later)) {
                $refused = $given;
            }
        }

        return $refused ?? throw new \LogicException('A permission is asked with no key.');
    }

    /**
     * The keys asked: one, or an every-record key and its mine twin.
     *
     * @param  Permission|list<Permission>  $permission  The key or the keys.
     * @return list<Permission>
     */
    private static function keysOf(Permission|array $permission): array
    {
        return $permission instanceof Permission ? [$permission] : $permission;
    }

    /**
     * Whether the caller may use an operation that requires one key, before any record is named. An every-record
     * key is given by roles, certifications, a key's grant and good standing's mark, and never a relationship; a
     * mine key by the relationships its operations name, by good standing or by being signed in where it is built
     * in for them, and never a role.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    private function checkOperationKey(Caller $caller, Permission $permission): true|Refusal
    {
        if ($permission->builtInForHolder(BuiltInHolder::SignedIn->value) && $caller->personId !== null && self::cameWithToken($caller) && ! self::isAuthorizedForItsSubjectAlone($caller)) {
            return true;
        }
        if ($this->setsListableFieldsForEveryone($caller, $permission)) {
            return true;
        }
        $byAgreementManager = in_array(Relationship::AgreementManager, self::through($permission), true);
        $bySteward = in_array(Relationship::CertificationSteward, self::through($permission), true);
        if (! self::cameWithToken($caller)) {
            return self::keyAloneMay($this->keyGrantOnce($caller), $permission) ? true : StandardRefusals::permissionMissing($permission);
        }
        if ($caller->personId === null) {
            return self::isAuthorizedForItsSubjectAlone($caller) && in_array(Relationship::ScopeSubject, self::through($permission), true) ? true : StandardRefusals::permissionMissing($permission);
        }
        $held = $this->getCallerGrants($caller);
        $bySource = $held->isGranted($permission);
        if ($bySource && $this->powers->isLive($caller)) {
            $this->uses->stamp($caller->personId, $held->listGrantsFor($permission));

            return true;
        }
        if ($this->inGoodStanding($caller, $permission)) {
            return true;
        }
        $relationships = self::through($permission);
        if (array_diff(array_map(static fn (Relationship $relationship): string => $relationship->value, $relationships), [Relationship::TaskListRole->value, Relationship::AgreementManager->value, Relationship::CertificationSteward->value, Relationship::Student->value]) !== []) {
            return true;
        }
        if (in_array(Relationship::TaskListRole, $relationships, true) && $held->listWholeRoles() !== []) {
            return $this->powers->isLive($caller) ? true : self::secondFactorNeeded($permission);
        }
        // Only an instructor has students: anyone else is answered as for a permission no relationship gives.
        if (in_array(Relationship::Student, $relationships, true) && $this->instructorReachingStudents($caller) !== null) {
            return $this->powers->isLive($caller) ? true : self::secondFactorNeededForStudents($permission);
        }
        if ($held->listLimitedGrants($permission) !== [] || ($permission === Permission::MembersPrivatePhotoEdit && $held->listLimitedGrants(Permission::MembersProgramFieldEdit) !== [])) {
            return $this->powers->isLive($caller) ? true : self::secondFactorNeeded($permission);
        }
        // A steward is let past to the record, whose certifications are asked there.
        if ($bySteward && ($held->isGranted(Permission::CertificationsCertificationEdit) || $held->listLimitedGrants(Permission::CertificationsCertificationEdit) !== [])) {
            return $this->powers->isLive($caller) ? true : self::secondFactorNeeded($permission);
        }
        $managesAgreements = $byAgreementManager ? $this->checkGrantForAllRecordsUnstamped($caller, Permission::MessagesDocumentSigningEdit) : null;
        if ($managesAgreements === true) {
            return true;
        }
        if ($bySource) {
            return self::secondFactorNeeded($permission);
        }
        if ($managesAgreements !== null && $managesAgreements->code === RefusalCode::SecondFactorNeeded) {
            return $managesAgreements;
        }

        return $this->stoppedCertificationNamed($caller, $permission) ?? StandardRefusals::permissionMissing($permission);
    }

    /**
     * The refusal for a missing permission that names the certification that would give it, where the
     * caller's person holds it through no source now but holds a certification that would, were the
     * holding counting (CERT-6, CERT-9): the one whose holding stopped last, expired, lapsed or revoked.
     * Null where none would, and where the caller may not see the person's holding of it, who is given the
     * standard words. Else, where a role the person holds in date would give it but for a certification it
     * needs that does not count for them (PRM-7), the refusal names that certification: the role is their
     * own, and so is what it needs of them. Asked only here, once the answer is that refusal, so a yes reads nothing of it; what
     * a certification gives is the certifications part's to say ({@see CertificationGrantSources}).
     *
     * @param  Caller  $caller  A caller with a person's token, refused.
     * @param  Permission  $permission  The permission missing.
     */
    private function stoppedCertificationNamed(Caller $caller, Permission $permission): ?Refusal
    {
        $personId = $caller->personId;
        if ($personId === null || ! self::carriesRoles($caller)) {
            return null;
        }
        $person = $this->callerPerson($caller);
        if ($person === null) {
            return null;
        }
        $source = $this->certifications->listStoppedSources($person->id, $permission)[0] ?? null;
        if ($source === null || $this->checkRecord($caller, [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView], $source->holding) !== true) {
            $needed = $this->needs->stoppedNaming($person->id, $permission);

            return $needed === null ? null : StandardRefusals::permissionMissingWhileRoleNeeds($permission, $needed->certification->name, $needed->revoked, $needed->since === null);
        }
        $name = $source->holding->certification->name;

        return $source->revoked ? StandardRefusals::permissionMissingSinceRevoked($permission, $name) : StandardRefusals::permissionMissingWhileRunOut($permission, $name);
    }

    /**
     * Whether the caller holds the permission for one record. Where no relationship reaches it and only
     * the caller's roles would have given it, were their powers live, the answer is that the second
     * factor is needed. Any other caller not given the record is refused at the records, naming the key
     * worked out from the keys and what the caller holds ({@see self::atRecords()}), exactly as an id of no
     * record is refused them, so the two answers are equal.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  What the operation requires: one key, or the every-record key
     *                                                   and its mine twin, either one answering, in the order of
     *                                                   {@see self::either()}.
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function checkRecord(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        $keys = self::keysOf($permission);

        return $this->atRecords($caller, $keys, $record, self::either(array_map(fn (Permission $one): \Closure => fn (): true|Refusal => $this->checkRecordPermission($caller, $one, $record, true), $keys), true));
    }

    /**
     * Whether the caller holds the permission for one record, as {@see checkRecord()} answers by the same
     * rule, without stamping any holding as used and without noting a program for the request's audit
     * entries. It is for a read that only works out what to show, since saying what may be done is no use
     * of a role (PRM-8), and it is never the guard of an act: an act asks {@see checkRecord()}.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function checkRecordUnstamped(Caller $caller, Permission|array $permission, object $record): true|Refusal
    {
        $keys = self::keysOf($permission);

        return $this->atRecords($caller, $keys, $record, self::either(array_map(fn (Permission $one): \Closure => fn (): true|Refusal => $this->checkRecordPermission($caller, $one, $record, false), $keys), true));
    }

    /**
     * The answer for a record as it leaves: a missing permission, for whichever key and whatever the reason (no
     * relationship, outside a limit, what the record tells of a person not seen), becomes the one refusal at the
     * records, made once for the keys asked ({@see RecordPermissions::refusedAtRecords()}): the first key the caller
     * does not hold for every record, else the key of the first session the record tells of a person that the
     * caller does not see of every person. Where the caller holds them all, the refusal is kept, since it names a
     * key the caller does not hold, as a document that must be signed names the permission to manage agreements.
     * A yes and every other refusal are as given.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Permission>  $keys  The keys asked, the every-record key first.
     * @param  object  $record  The record.
     * @param  true|Refusal  $result  The answer over the keys together.
     */
    private function atRecords(Caller $caller, array $keys, object $record, true|Refusal $result): true|Refusal
    {
        if ($result === true || $result->code !== RefusalCode::PermissionMissing || $result->message === self::SHARED_NOT_CHANGED) {
            return $result;
        }
        $classes = $record instanceof PersonDisclosure ? $record->disclosures() : [];

        return RecordPermissions::refusedAtRecords($keys, $classes, fn (Permission $key): true|Refusal => $this->checkGrantForAllRecordsUnstamped($caller, $key)) ?? $result;
    }

    /**
     * Whether the caller holds the permission for every record, as {@see checkAllRecords()} answers by
     * the same rule, without stamping any holding as used: for a read that only works out what an answer
     * holds, since deciding what to show is no use of a role (PRM-8). A caller who sets, for every person, each
     * field a program may list holds `members.programField.edit` for every person, as it reaches each one by it
     * ({@see setsListableFieldsForEveryone()}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    #[\Override]
    public function checkAllRecordsUnstamped(Caller $caller, Permission $permission): true|Refusal
    {
        return $this->setsListableFieldsForEveryone($caller, $permission) ? true : $this->checkGrantForAllRecordsUnstamped($caller, $permission);
    }

    /**
     * The answer of {@see checkRecord()}, stamping and noting what gave a yes only where it is a use.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     * @param  bool  $use  Whether the answer is a use, which stamps the holdings and notes the programs that gave it.
     */
    private function checkRecordPermission(Caller $caller, Permission $permission, object $record, bool $use): true|Refusal
    {
        $reached = $this->checkAuthorization($caller, $permission, $record, $use);
        if ($reached !== true || ! $record instanceof PersonDisclosure) {
            return $reached;
        }
        $person = $record->subjectId();

        return $person === null || ToldClasses::isAllVisible($record->disclosures(), $this->visibleClasses($caller, $person)) ? true : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether the caller holds the permission for every record, as {@see checkAllRecords()} answers,
     * stamping the holdings that gave it only where the answer is a use.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  bool  $use  Whether the answer is a use.
     */
    private function checkGrantForAllRecords(Caller $caller, Permission $permission, bool $use): true|Refusal
    {
        return $use ? $this->checkAllRecords($caller, $permission) : $this->checkGrantForAllRecordsUnstamped($caller, $permission);
    }

    /**
     * Whether the caller reaches one record by the permission, before what it tells of a person is asked.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     * @param  bool  $use  Whether the answer is a use, which stamps the holdings and notes the programs that gave it.
     */
    private function checkAuthorization(Caller $caller, Permission $permission, object $record, bool $use): true|Refusal
    {
        if ($record instanceof Person && $this->setsListableFieldsForEveryone($caller, $permission)) {
            return true;
        }
        $byAgreementManager = $this->writtenByAgreementManagers($caller, $permission, $record, $use);
        if ($byAgreementManager !== null) {
            return $byAgreementManager;
        }
        $everyRecord = $this->checkGrantForAllRecords($caller, $permission, $use);
        if ($everyRecord === true) {
            return true;
        }
        if ($this->ownInGoodStanding($caller, $permission, $record)) {
            return true;
        }
        if (! self::cameWithToken($caller)) {
            if ($this->isPointedAt($caller, $permission, $record)) {
                return true;
            }

            return $everyRecord;
        }
        $limited = $this->checkLimitedGrant($caller, $permission, $record, $use);
        if ($limited === true) {
            return true;
        }
        $byProgramField = $this->throughProgramFields($caller, $permission, $record, $use);
        if ($byProgramField !== null) {
            return $byProgramField;
        }
        $lapsed = $everyRecord->code === RefusalCode::SecondFactorNeeded || $limited?->code === RefusalCode::SecondFactorNeeded;
        $through = self::through($permission);
        if ($through === []) {
            return $lapsed ? self::secondFactorNeeded($permission) : ($limited ?? StandardRefusals::permissionMissing($permission));
        }

        $reached = $this->listGrantingRelationships($caller, $permission, $record);
        if ($use && in_array(Relationship::TaskListRole, $reached, true) && $caller->personId !== null) {
            $this->uses->stamp($caller->personId, $this->getCallerGrants($caller)->listGrantsForRoles($this->sharedRoles($caller, $record)));
        }
        if ($reached !== []) {
            return true;
        }
        $byTaskListRole = in_array(Relationship::TaskListRole, $through, true) && $this->sharedRoles($caller, $record) !== [];
        if ($lapsed || $byTaskListRole) {
            return self::secondFactorNeeded($permission);
        }
        if (in_array(Relationship::Instructor, $through, true) && ! $this->powers->isLive($caller) && $this->teaches($caller, $record, InstructorAuthorization::of([$permission]))) {
            return self::secondFactorNeededToTeach($permission);
        }
        if (in_array(Relationship::ProgramInstructor, $through, true) && ! $this->powers->isLive($caller) && $this->teachesProgram($caller, $record)) {
            return self::secondFactorNeededToSchedule($permission);
        }
        if (in_array(Relationship::Student, $through, true) && ! $this->powers->isLive($caller) && $record instanceof Person && $this->isStudent($caller, $record)) {
            return self::secondFactorNeededForStudents($permission);
        }
        $audience = $record instanceof AudienceRecord ? $record->audience() : null;
        if ($audience !== null && in_array(Relationship::Audience, $through, true)) {
            return $this->audienceExcludes($audience);
        }
        $sharedWith = $record instanceof SharedRecord ? $record->sharedPermission() : null;
        if ($sharedWith !== null && $this->checkGrantForAllRecords($caller, $sharedWith, $use) === true) {
            return self::sharedNotChanged($permission);
        }

        return $limited ?? StandardRefusals::permissionMissing($permission);
    }

    /**
     * The answer for a record by a permission given through `agreementManager` (CNT-7, AGR-1): a record that
     * must be signed is reached by a caller who holds the permission to manage agreements for every record, as
     * that permission answers them, the second factor asked where their roles' powers are not live, and the
     * permission itself held by a role gives it nothing there; any other record is reached by the permission
     * held for every record, as before the relationship was listed, and by its certifications' stewards where
     * the permission is given through `certificationSteward` too ({@see writtenByStewards()}). Null where the
     * permission is not given through `agreementManager`.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     * @param  bool  $use  Whether the answer is a use, which stamps the holdings that gave it.
     */
    private function writtenByAgreementManagers(Caller $caller, Permission $permission, object $record, bool $use): true|Refusal|null
    {
        if (! in_array(Relationship::AgreementManager, self::twinThrough($permission), true)) {
            return null;
        }
        if (self::mustBeSigned($record)) {
            return $this->checkGrantForAllRecords($caller, Permission::MessagesDocumentSigningEdit, $use);
        }
        $everyRecord = $this->checkGrantForAllRecords($caller, $permission, $use);

        return $everyRecord === true ? true : ($this->writtenByStewards($caller, $permission, $record) ?? $everyRecord);
    }

    /**
     * The answer for a record by a permission given through `certificationSteward` (CNT-7, PRM-5): true where
     * the caller is a steward of the record ({@see getStewardAuthorization()}); the second factor, naming the permission,
     * where only the roles' powers stand between them; null otherwise.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     */
    private function writtenByStewards(Caller $caller, Permission $permission, object $record): true|Refusal|null
    {
        if (! in_array(Relationship::CertificationSteward, self::twinThrough($permission), true)) {
            return null;
        }

        return match ($this->getStewardAuthorization($caller, $record)) {
            true => true,
            false => self::secondFactorNeeded($permission),
            null => null,
        };
    }

    /**
     * Whether the caller is a steward of a record ({@see CertificationStewardedRecord}): true where the record's
     * certifications' stewards write it and the caller holds the permission to manage every one of them, as this
     * function answers it for each; false where only the roles' powers stand between them; null otherwise, and
     * for a caller who manages no certification, who is asked nothing of the record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     */
    private function getStewardAuthorization(Caller $caller, object $record): ?bool
    {
        if (! $record instanceof CertificationStewardedRecord || ! $this->managesSomeCertification($caller)) {
            return null;
        }
        $certifications = $record->stewardCertifications();
        if ($certifications === []) {
            return null;
        }
        foreach ($certifications as $certification) {
            $result = $this->checkRecord($caller, Permission::CertificationsCertificationEdit, $certification);
            if ($result !== true) {
                return $result->code === RefusalCode::SecondFactorNeeded ? false : null;
            }
        }

        return true;
    }

    /**
     * Whether the caller holds the permission to manage certifications for some record: for every one, or by a
     * holding limited to an area or a program, with or without the roles' powers live. Asked of what the caller
     * holds already, so it reads nothing of a record.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function managesSomeCertification(Caller $caller): bool
    {
        if (! self::cameWithToken($caller)) {
            return $this->isKeyGranted($caller, Permission::CertificationsCertificationEdit);
        }
        $held = $this->getCallerGrants($caller);

        return $held->isGranted(Permission::CertificationsCertificationEdit) || $held->listLimitedGrants(Permission::CertificationsCertificationEdit) !== [];
    }

    /**
     * Whether a record must be signed, so that whoever manages agreements writes it ({@see AgreementManagedRecord}).
     *
     * @param  object  $record  The record.
     */
    private static function mustBeSigned(object $record): bool
    {
        return $record instanceof AgreementManagedRecord && $record->mustBeSigned();
    }

    /**
     * The relationships through which the caller reaches a record by the permission: those the
     * permission's catalogue row names that the caller holds to the record and their credential lets
     * count. Empty where none does, as for a caller who reaches it only by a role or not at all. An
     * operation that acts differently by how its record was reached, as signing on a handed-over screen
     * does, reads it here and never from the token's scopes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission|list<Permission>  $permission  The permission, or an every-record key and its mine twin.
     * @param  object  $record  The record.
     * @return list<Relationship> In the order the mine key names them.
     */
    #[\Override]
    public function listGrantingRelationships(Caller $caller, Permission|array $permission, object $record): array
    {
        $through = [];
        foreach (self::keysOf($permission) as $one) {
            foreach (self::through($one) as $relationship) {
                if (! in_array($relationship, $through, true)) {
                    $through[] = $relationship;
                }
            }
        }
        if (! self::cameWithToken($caller) || $through === []) {
            return [];
        }
        $found = self::values(self::withinScope($caller, $this->relationshipsTo($caller, $caller->personId, $record, $through, InstructorAuthorization::of(self::keysOf($permission))), $record instanceof AudienceRecord && $record->audience() === null));

        return array_values(array_filter($through, static fn (Relationship $relationship): bool => in_array($relationship->value, $found, true)));
    }

    /**
     * Whether the caller's limited holdings reach the record: true where the record is under their limits
     * taken together, with the role's powers live; the refusal that the second factor is needed where only
     * the powers are missing; `permissionMissing`, naming the permission, where a limited holding gives it
     * and the record is under none of its limits, which leaves as the refusal at the records, as an id of no
     * record does; null where no limited holding gives it, or the record is not one a limit can reach.
     *
     * A yes stamps only the holdings it needed: each limit is left out in turn and kept only where the
     * record is not covered without it.
     *
     * @param  Caller  $caller  A caller with a token.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     * @param  bool  $use  Whether the answer is a use, which stamps the holdings and notes the programs that gave it.
     */
    private function checkLimitedGrant(Caller $caller, Permission $permission, object $record, bool $use): true|Refusal|null
    {
        $permissionGrants = $this->getCallerGrants($caller)->listLimitedGrants($permission);
        if ($caller->personId !== null && $permissionGrants !== [] && ! $record instanceof LimitedRecord && ($record instanceof Person || $record instanceof RecordOfPerson)) {
            return $this->limitedToStudents($caller, $permission, $record, $permissionGrants, $use);
        }
        if (! $record instanceof LimitedRecord || $caller->personId === null || $permissionGrants === []) {
            return null;
        }
        $limits = static fn (array $permissionGrants): array => array_values(array_map(static fn (LimitedGrant $permissionGrant): GrantLimit => $permissionGrant->limit, $permissionGrants));
        if (! $record->isUnderLimits($limits($permissionGrants))) {
            return StandardRefusals::permissionMissing($permission);
        }
        if (! $this->powers->isLive($caller)) {
            return self::secondFactorNeeded($permission);
        }
        $needed = $permissionGrants;
        foreach ($permissionGrants as $index => $permissionGrant) {
            $without = $needed;
            unset($without[$index]);
            if ($without !== [] && $record->isUnderLimits($limits($without))) {
                $needed = $without;
            }
        }
        // A record that is both under a limit and of one person is reached by a program limit only where its person is
        // also the holder's student through that program, both together (PRM-5).
        $byProgram = array_values(array_filter($needed, static fn (LimitedGrant $permissionGrant): bool => $permissionGrant->limit->type === HoldingLimitType::Program));
        if ($record instanceof RecordOfPerson && $byProgram !== [] && count($byProgram) === count($needed)) {
            return $this->limitedToStudents($caller, $permission, $record, $byProgram, $use) ?? StandardRefusals::permissionMissing($permission);
        }
        if ($use) {
            $this->uses->stamp($caller->personId, GrantRef::distinct(array_values(array_map(static fn (LimitedGrant $permissionGrant): GrantRef => $permissionGrant->ref, $needed))));
        }

        return true;
    }

    /**
     * Whether the caller's limited holdings reach a person, or a record of one person, by any permission a
     * role limited to a program holds (PRM-5, EVT-1): only where the person is the holder's student
     * through a program of one of their limits, as the programs part answers it, and only while the holder
     * is on that program's list of instructors, counting now, so a holder who is no instructor of the program,
     * or is still named on a session of it but off its list, reaches nobody by it. A person under none is refused,
     * naming the permission, which leaves as the refusal at the records; null where no limit of the holder can reach a person, so the record is
     * reached otherwise or not at all. A yes stamps the holdings of the programs that covered them.
     *
     * @param  Caller  $caller  A caller with a token and a person.
     * @param  Permission  $permission  What the operation requires.
     * @param  Person|RecordOfPerson  $record  The person or the record of one person.
     * @param  non-empty-list<LimitedGrant>  $permissionGrants  What the caller's limited holdings give of the permission.
     * @param  bool  $use  Whether the answer is a use, which stamps the holdings and notes the programs that gave it.
     */
    private function limitedToStudents(Caller $caller, Permission $permission, Person|RecordOfPerson $record, array $permissionGrants, bool $use): true|Refusal|null
    {
        $byProgram = array_values(array_filter($permissionGrants, static fn (LimitedGrant $permissionGrant): bool => $permissionGrant->limit->type === HoldingLimitType::Program));
        if ($byProgram === [] || self::isAuthorizedForItsSubjectAlone($caller) || $caller->personId === null) {
            return null;
        }
        $holder = $this->callerPerson($caller);
        $personKey = $record instanceof Person ? $record->id : $record->personKey();
        if ($holder === null) {
            return StandardRefusals::permissionMissing($permission);
        }
        $programs = Program::query()->whereIn('public_id', array_values(array_unique(array_map(static fn (LimitedGrant $permissionGrant): string => $permissionGrant->limit->recordId, $byProgram))))->pluck('id', 'public_id')->all();
        $needed = [];
        $through = [];
        $listedOn = $this->listedOn($caller);
        foreach ($byProgram as $permissionGrant) {
            $programKey = $programs[$permissionGrant->limit->recordId] ?? null;
            // Only an instructor on the program's list, counting now, reaches its students by its limit: being named on a class is not enough.
            if ($programKey !== null && in_array((int) $programKey, $listedOn, true) && $this->students->listStudents($holder->id, [$personKey], (int) $programKey) !== []) {
                $needed[] = $permissionGrant->ref;
                $through[] = $permissionGrant->limit->recordId;
            }
        }
        if ($needed === []) {
            return StandardRefusals::permissionMissing($permission);
        }
        if (! $this->powers->isLive($caller)) {
            return self::secondFactorNeeded($permission);
        }
        if (! $use) {
            return true;
        }
        $this->uses->stamp($caller->personId, GrantRef::distinct($needed));
        foreach ($through as $programPublicId) {
            $this->requestAuthorization->throughProgram($programPublicId);
        }

        return true;
    }

    /**
     * The answer, for a person, of `members.programField.edit`, and of the private photo's own set,
     * `members.privatePhoto.edit`, to a caller who holds `members.programField.edit` within a program: true where
     * the person is their student through a program that lists a field, the photo for the photo's set
     * ({@see getProgramFieldAccess()}); the second factor where only the powers are not live; otherwise
     * `permissionMissing`, naming the permission, which leaves as the refusal at the records whether or not
     * the caller sees the person's name. Null for any other permission, record or caller, which is answered otherwise.
     *
     * @param  Caller  $caller  A caller with a token.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record.
     * @param  bool  $use  Whether the answer is a use, which stamps the holdings and notes the programs that gave it.
     */
    private function throughProgramFields(Caller $caller, Permission $permission, object $record, bool $use): true|Refusal|null
    {
        if (! in_array($permission, [Permission::MembersProgramFieldEdit, Permission::MembersPrivatePhotoEdit], true) || ! $record instanceof Person || $caller->personId === null
            || $this->getCallerGrants($caller)->listLimitedGrants(Permission::MembersProgramFieldEdit) === []) {
            return null;
        }
        $gives = static fn (ProgramFieldAccess $authorization): bool => $permission === Permission::MembersPrivatePhotoEdit ? $authorization->isGranted(InstructorEditableField::PrivatePhoto) : $authorization->items !== [];
        if (! $this->powers->isLive($caller)) {
            return $gives($this->getProgramFieldAuthorization($caller, $record, null)) ? self::secondFactorNeeded($permission) : null;
        }
        if ($gives($use ? $this->getProgramFieldAccess($caller, $record) : $this->getProgramFieldAuthorization($caller, $record, null))) {
            return true;
        }

        return StandardRefusals::permissionMissing($permission);
    }

    /**
     * What the caller may set of a person through programs, and so read (EVT-1, MEM-13): each field listed by
     * a program through which the person is the caller's student, where the caller is on that program's list
     * of instructors, counting now, and holds `members.programField.edit` within it, with their roles' powers
     * live. Nothing for the caller's own record, a key, a token issued for one record or one that carries no
     * roles. A yes stamps the holdings that gave it and notes their programs for the request's writes.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  ?int  $programKey  Through this program alone; null for any.
     */
    #[\Override]
    public function getProgramFieldAccess(Caller $caller, Person $person, ?int $programKey = null): ProgramFieldAccess
    {
        // Worked out before the powers are asked, so a caller who holds nothing within a program, or reads their own record, asks nothing more.
        $authorization = $this->getProgramFieldAuthorization($caller, $person, $programKey);
        if ($authorization->items === [] || ! $this->powers->isLive($caller)) {
            return ProgramFieldAccess::none();
        }
        if ($caller->personId !== null) {
            $this->uses->stamp($caller->personId, $authorization->grants);
            foreach ($authorization->programs as $programPublicId) {
                $this->requestAuthorization->throughProgram($programPublicId);
            }
        }

        return $authorization;
    }

    /**
     * The items of one program's list that the caller may set for the person now ({@see ProgramFieldDecider}):
     * those {@see getProgramFieldAccess()} gives through the program, and those whose own set the caller holds for
     * every person, live, where they see the class of the item's value and may read the program. Whether
     * the field's own set is held is asked without stamping it and the program is noted only as
     * {@see getProgramFieldAccess()} notes it, since saying what may be set is no use of a role (PRM-8): the set
     * asks {@see getTakenAccess()}. It reads a fixed number of statements, however long the list.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     */
    #[\Override]
    public function getSettableAccess(Caller $caller, Person $person, Program $program): ProgramFieldAccess
    {
        return $this->settable($caller, $person, $program)[0];
    }

    /**
     * What a set through a program may take of the items sent ({@see ProgramFieldDecider}), as
     * {@see getSettableAccess()} answers. Where it gives every item sent, the set is a use: the program is
     * noted for the request's writes, so every change the set writes names it, and each item given by the
     * field's own set stamps the holdings that give that set. Where it refuses one, nothing is stamped or
     * noted beyond what {@see getProgramFieldAccess()} does.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     * @param  list<EditableFieldItem>  $items  The items sent.
     */
    #[\Override]
    public function getTakenAccess(Caller $caller, Person $person, Program $program, array $items): ProgramFieldAccess
    {
        [$authorization, $own] = $this->settable($caller, $person, $program);
        foreach ($items as $item) {
            if (! $authorization->isItemGranted($item)) {
                return $authorization;
            }
        }
        if ($items === []) {
            return $authorization;
        }
        $this->requestAuthorization->throughProgram($program->public_id);
        $stamped = [];
        foreach ($items as $item) {
            $permission = $item->field->ownSetPermission();
            if (in_array($item->identity(), $own, true) && ! isset($stamped[$permission->value])) {
                $stamped[$permission->value] = true;
                $this->checkAllRecords($caller, $permission);
            }
        }

        return $authorization;
    }

    /**
     * What {@see getSettableAccess()} answers, with the identities of the items given by the field's own set
     * and not by teaching. Nothing for the caller's own record: their own person's, or for a key, its
     * maker's, as the direct sets refuse it (PRM-10).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     * @return array{0: ProgramFieldAccess, 1: list<string>}
     */
    private function settable(Caller $caller, Person $person, Program $program): array
    {
        $listed = $program->retired_at === null ? ($this->fieldLists->getListsByProgram([$program->id])[$program->id] ?? []) : [];
        if ($listed === [] || $this->isOwnRecord($caller, $person)) {
            return [ProgramFieldAccess::none(), []];
        }
        $taught = $this->getProgramFieldAccess($caller, $person, $program->id);
        $left = array_values(array_filter($listed, static fn (EditableFieldItem $item): bool => ! $taught->isItemGranted($item)));
        $own = $left === [] ? [] : $this->setByOwnSet($caller, $person, $program, $left);

        return [new ProgramFieldAccess(array_values(array_filter($listed, static fn (EditableFieldItem $item): bool => $taught->isItemGranted($item) || in_array($item->identity(), $own, true))), $taught->grants, $taught->programs), $own];
    }

    /**
     * Whether the person is the caller's own record: the caller's own person, or the maker of the key that
     * calls alone, since a key acts within its maker's authority.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     */
    private function isOwnRecord(Caller $caller, Person $person): bool
    {
        if ($caller->personId !== null) {
            return $caller->personId->equals($person->publicId());
        }
        $by = $this->actors->of($caller);

        return $by !== null && $by->isKey() && $this->responsible->is($by, $person->id);
    }

    /**
     * The identities of the items the caller sets of a person by each field's own set, held for every
     * person and live: the private photo by its own permission, and a date of birth, an emergency contact
     * or one of the organization's fields only where the caller also sees the class of its value, as that
     * field's own set asks (nobody writes a value they cannot read back). Nothing from a program the caller
     * may not read, so the answer tells nothing of its list.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  Program  $program  The program.
     * @param  list<EditableFieldItem>  $items  The program's items not given by teaching.
     * @return list<string>
     */
    private function setByOwnSet(Caller $caller, Person $person, Program $program, array $items): array
    {
        $held = [];
        foreach ($items as $item) {
            $permission = $item->field->ownSetPermission();
            $held[$permission->value] ??= $this->checkGrantForAllRecordsUnstamped($caller, $permission) === true;
        }
        if (! in_array(true, $held, true) || $this->checkRecord($caller, [Permission::EventsProgramView, Permission::EventsProgramMineView], $program) !== true) {
            return [];
        }
        $seen = $this->visibleClasses($caller, $person->publicId());
        $keys = array_values(array_filter(array_map(static fn (EditableFieldItem $item): ?string => $item->profileFieldKey, $items), static fn (?string $key): bool => $key !== null));
        $classes = [];
        foreach ($keys === [] ? [] : ProfileField::query()->whereIn('key', $keys)->whereNull('retired_at')->get() as $field) {
            $classes[$field->key] = $field->visibility->visibilityClass();
        }
        $given = [];
        foreach ($items as $item) {
            $class = match ($item->field) {
                InstructorEditableField::PrivatePhoto => null,
                InstructorEditableField::DateOfBirth => VisibilityClass::Private,
                InstructorEditableField::EmergencyContact => VisibilityClass::Profile,
                // A field no longer in use is given to nobody.
                InstructorEditableField::ProfileField => $classes[(string) $item->profileFieldKey] ?? false,
            };
            if (($held[$item->field->ownSetPermission()->value] ?? false) && $class !== false && ($class === null || in_array($class, $seen, true))) {
                $given[] = $item->identity();
            }
        }

        return $given;
    }

    /**
     * Whether the permission is `members.programField.edit` and the caller holds, for every person and live,
     * the own set of a field a program may list ({@see InstructorEditableField::ownSetPermission()}), so that
     * they reach every person by it as they do by that set, and the program's list gives them what that set
     * gives ({@see getSettableAccess()}). A yes stamps nothing, at either step: the set stamps the holding
     * that gave each field it takes ({@see getTakenAccess()}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     */
    private function setsListableFieldsForEveryone(Caller $caller, Permission $permission): bool
    {
        if ($permission !== Permission::MembersProgramFieldEdit) {
            return false;
        }
        foreach (array_unique(array_map(static fn (InstructorEditableField $field): string => $field->ownSetPermission()->value, InstructorEditableField::cases())) as $own) {
            if ($this->checkGrantForAllRecordsUnstamped($caller, Permission::from($own)) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * What {@see getProgramFieldAccess()} gives, worked out whether or not the roles' powers are live, stamping and
     * noting nothing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     * @param  ?int  $programKey  Through this program alone; null for any.
     */
    private function getProgramFieldAuthorization(Caller $caller, Person $person, ?int $programKey): ProgramFieldAccess
    {
        if (! self::cameWithToken($caller) || $caller->personId === null || self::isAuthorizedForItsSubjectAlone($caller) || ! self::isAuthorizedForOthers($caller)
            || $caller->personId->equals($person->publicId())) {
            return ProgramFieldAccess::none();
        }
        $byProgram = array_values(array_filter($this->getCallerGrants($caller)->listLimitedGrants(Permission::MembersProgramFieldEdit), static fn (LimitedGrant $permissionGrant): bool => $permissionGrant->limit->type === HoldingLimitType::Program));
        $holder = $byProgram === [] ? null : $this->callerPerson($caller);
        if ($holder === null) {
            return ProgramFieldAccess::none();
        }
        $programs = Program::query()->whereIn('public_id', array_values(array_unique(array_map(static fn (LimitedGrant $permissionGrant): string => $permissionGrant->limit->recordId, $byProgram))))->pluck('id', 'public_id')->all();
        $listedOn = $this->listedOn($caller);
        $lists = $this->fieldLists->getListsByProgram(array_values(array_map(intval(...), $programs)));
        $items = [];
        $grants = [];
        $through = [];
        foreach ($byProgram as $permissionGrant) {
            $key = isset($programs[$permissionGrant->limit->recordId]) ? (int) $programs[$permissionGrant->limit->recordId] : null;
            // Only the program's own list says which fields, and only an instructor on its list reaches its students by its limit.
            if ($key === null || ($programKey !== null && $key !== $programKey) || ($lists[$key] ?? []) === [] || ! in_array($key, $listedOn, true)
                || $this->students->listStudents($holder->id, [$person->id], $key) === []) {
                continue;
            }
            foreach ($lists[$key] as $item) {
                $items[$item->identity()] ??= $item;
            }
            $grants[] = $permissionGrant->ref;
            $through[] = $permissionGrant->limit->recordId;
        }

        return new ProgramFieldAccess(array_values($items), GrantRef::distinct($grants), array_values(array_unique($through)));
    }

    /**
     * Whether the caller holds a permission held in good standing by being in good standing or grace now:
     * a person with a token not issued for one record, since good standing is the person's and not a role's
     * (DIR-2), never a key alone or a link's or a hand-over's token.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function inGoodStanding(Caller $caller, Permission $permission): bool
    {
        if ((! $permission->grantedInGoodStanding() && ! self::standingOwnAlone($permission)) || $caller->personId === null || ! self::cameWithToken($caller) || self::isAuthorizedForItsSubjectAlone($caller)) {
            return false;
        }
        $person = $this->callerPerson($caller);

        return $person !== null && $this->isMemberNow($person);
    }

    /**
     * Whether the caller holds a permission that good standing gives for one's own record alone, for a record
     * that is their own person, by being in good standing or grace now (REF-1, SEC-10).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record a path id was resolved to.
     */
    private function ownInGoodStanding(Caller $caller, Permission $permission, object $record): bool
    {
        return self::standingOwnAlone($permission) && $record instanceof Person && $caller->personId !== null
            && $caller->personId->equals($record->publicId()) && $this->inGoodStanding($caller, $permission);
    }

    /**
     * The permissions held in good standing that the person holds now by their standing alone.
     *
     * @param  Person  $person  The person.
     * @return list<Permission>
     */
    #[\Override]
    public function listGrantedByStatus(Person $person): array
    {
        $marked = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->grantedInGoodStanding()));

        return $marked === [] || ! $this->isMemberNow($person) ? [] : $marked;
    }

    /**
     * The permissions the caller holds apart from any one record: what their roles give, whole or within a
     * limit, live or not, and what they hold by their standing, read from what the function already holds
     * ({@see getCallerGrants()}, {@see listGrantedByStatus()}). A token that carries no roles holds nothing a role gives, and
     * a token issued for one record holds neither. A personal token its person narrowed holds only what
     * its choice gives an area of, and what only a role gives only with the admin work ({@see TokenChoice}).
     *
     * @param  Caller  $caller  Who is calling.
     * @return list<Permission>
     */
    #[\Override]
    public function listGrantedWithoutRecords(Caller $caller): array
    {
        if (! self::cameWithToken($caller) || self::isAuthorizedForItsSubjectAlone($caller) || $caller->personId === null) {
            return [];
        }
        $held = $this->getCallerGrants($caller);
        $person = $this->callerPerson($caller);
        $byStatus = $person === null ? [] : $this->listGrantedByStatus($person);

        return array_values(array_filter(
            Permission::cases(),
            static fn (Permission $permission): bool => ($held->isGranted($permission) || $held->listLimitedGrants($permission) !== [] || in_array($permission, $byStatus, true))
                && TokenChoice::isGrantedInArea($caller, $permission),
        ));
    }

    /**
     * Whether the person is in good standing or in grace now, which gives each permission held so.
     *
     * @param  Person  $person  The person.
     */
    private function isMemberNow(Person $person): bool
    {
        return $this->statuses->getStatusNow($person)->status?->isMember() ?? false;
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
        return $this->listVisibleClassesForPerson($caller, $personId, false);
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
        return $this->listVisibleClassesForPerson($caller, $personId, true);
    }

    /**
     * Whether the caller teaches the class a record a path names is of, by a permission the relationship
     * `instructor` gives, with a credential that lets that relationship count, their second factor live
     * or not; or, for a key that calls alone, whether it is the key of hardware pointed at that class
     * ({@see isPointedAt()}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function isInstructorOf(Caller $caller, Permission $permission, object $record): bool
    {
        if (! self::cameWithToken($caller)) {
            return $this->isPointedAt($caller, $permission, $record);
        }

        return in_array(Relationship::Instructor, self::twinThrough($permission), true)
            && self::withinScope($caller, [Relationship::Instructor]) !== [] && $this->teaches($caller, $record);
    }

    /**
     * Whether a key that calls alone reaches a record by a permission only as the key of hardware pointed
     * at the record's event (HW-11): its hardware reaches the event now, the key holds the permission, the
     * permission is one an instructor of a class holds over it, and the record is the event, one of its
     * registrations or one of their check-ins ({@see PointedHardwareRecord}). Such a key reaches, by its
     * shape, those records of that one class, and nothing else of it, such as the hardware pointed at it,
     * and nothing of another event.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  object  $record  The record.
     */
    #[\Override]
    public function isPointedAt(Caller $caller, Permission $permission, object $record): bool
    {
        if (self::cameWithToken($caller) || $caller->integrationKeyId === null || ! $record instanceof PointedHardwareRecord || ! in_array(Relationship::Instructor, self::twinThrough($permission), true)) {
            return false;
        }
        $keyGrant = $this->keys->getGrant($caller->integrationKeyId);

        return ! $keyGrant->everyRecord && $keyGrant->sessionKey !== null && in_array($permission, $keyGrant->granted, true) && $record->instructedSessionKey() === $keyGrant->sessionKey;
    }

    /**
     * The person a record a path names is about: the person, or the person a record of one person
     * belongs to.
     *
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function getPersonId(object $record): ?PublicId
    {
        $person = match (true) {
            $record instanceof Person => $record,
            $record instanceof RecordOfPerson => Person::query()->whereKey($record->personKey())->first(),
            default => null,
        };

        return $person?->publicId();
    }

    /**
     * The person a record a path names is billed to: the payer of a record billed to a person of its own,
     * and whoever registered and paid a registration for someone else, who keeps it whether or not they are
     * related to its person now (PRM-15, EVT-3).
     *
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function getPayerId(object $record): ?PublicId
    {
        $key = match (true) {
            $record instanceof RecordPaidByPerson => $record->payerKey(),
            $record instanceof RecordRegisteredByPerson => $record->registrarKey(),
            default => null,
        };

        return $key === null ? null : Person::query()->whereKey($key)->first()?->publicId();
    }

    /**
     * The classes of one person's fields the caller sees, or would see were their role's powers live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @param  bool  $asIfLive  Whether a role whose powers are not live counts.
     * @return list<VisibilityClass>
     */
    private function listVisibleClassesForPerson(Caller $caller, PublicId $personId, bool $asIfLive): array
    {
        if (self::isAuthorizedForItsSubjectAlone($caller)) {
            return $this->listVisibleToSubject($caller, [$personId->value])[$personId->value];
        }
        $visible = [];
        $toPerson = null;
        foreach (VisibilityClass::cases() as $class) {
            $held = $this->checkGrantForAllRecordsUnstamped($caller, $class->getVisibilityPermission());
            if ($held === true || ($asIfLive && $held->code === RefusalCode::SecondFactorNeeded)) {
                $visible[] = $class;

                continue;
            }
            if ($caller->personId === null) {
                continue;
            }
            if ($toPerson === null) {
                $subject = $this->people->find($personId->value);
                $student = $subject !== null && ($asIfLive || $this->powers->isLive($caller)) && $this->isStudent($caller, $subject) ? [Relationship::Student] : [];
                $toPerson = $subject === null ? [] : self::values(self::withinScope($caller, [...$this->betweenCaller($caller, $subject), ...$student]));
            }
            if (array_intersect(self::values($class->listVisibleThrough()), $toPerson) !== []) {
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
    public function listVisibleClasses(Caller $caller, array $people): array
    {
        if (self::isAuthorizedForItsSubjectAlone($caller)) {
            return $this->listVisibleToSubject($caller, array_map(static fn (Person $person): string => $person->public_id, $people));
        }
        $everyone = [];
        foreach (VisibilityClass::cases() as $class) {
            $everyone[$class->value] = $this->checkGrantForAllRecordsUnstamped($caller, $class->getVisibilityPermission()) === true;
        }
        $asked = $caller->personId !== null && in_array(false, $everyone, true);
        $through = $asked ? $this->relationships->getRelationshipsByPerson($caller->personId, $people) : [];
        $students = $asked ? array_flip($this->listStudentsAmong($caller, $people)) : [];
        $answers = [];
        foreach ($people as $person) {
            $toPerson = self::values(self::withinScope($caller, [...$through[$person->id] ?? [], ...(isset($students[$person->id]) ? [Relationship::Student] : [])]));
            $visible = [];
            foreach (VisibilityClass::cases() as $class) {
                if ($everyone[$class->value] || array_intersect(self::values($class->listVisibleThrough()), $toPerson) !== []) {
                    $visible[] = $class;
                }
            }
            $answers[$person->public_id] = $visible;
        }

        return $answers;
    }

    /**
     * The people of a list the caller holds a permission for, as {@see checkRecordUnstamped()} answers an
     * operation open to the every-record key and its mine twin: every one where the caller holds the key for
     * every record, else those the twin's relationships reach, within the token's scope, read with the
     * relationships to them all at once and the caller's students once. A holding limited to some records
     * gives none here. Nothing is stamped.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $every  The every-record key.
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the row keys of those held.
     */
    #[\Override]
    public function listAuthorizedPeopleUnstamped(Caller $caller, Permission $every, array $people): array
    {
        if ($people === []) {
            return [];
        }
        if ($this->checkGrantForAllRecordsUnstamped($caller, $every) === true) {
            return array_fill_keys(array_map(static fn (Person $person): int => $person->id, $people), true);
        }
        $twin = self::values(self::twinThrough($every));
        if ($twin === [] || $caller->personId === null || ! self::cameWithToken($caller)) {
            return [];
        }
        $through = $this->relationships->getRelationshipsByPerson($caller->personId, $people);
        $students = in_array(Relationship::Student->value, $twin, true) ? array_flip($this->listStudentsAmong($caller, $people)) : [];
        $held = [];
        foreach ($people as $person) {
            $toPerson = self::values(self::withinScope($caller, [...$through[$person->id] ?? [], ...(isset($students[$person->id]) ? [Relationship::Student] : [])]));
            if (array_intersect($twin, $toPerson) !== []) {
                $held[$person->id] = true;
            }
        }

        return $held;
    }

    /**
     * The classes a token issued for one record sees of each of some people's fields: what `own` shows,
     * of the subject's own person alone (the subject where it is a person, or the person a record of one
     * person belongs to), and nothing of anyone else or with no subject.
     *
     * @param  Caller  $caller  A caller whose token reaches its subject alone.
     * @param  list<string>  $personIds  The people's public ids.
     * @return array<string, list<VisibilityClass>> By each person's public id.
     */
    private function listVisibleToSubject(Caller $caller, array $personIds): array
    {
        $subject = $this->subjects->getSubject($caller);
        $subjectPerson = $subject === null ? null : $this->getPersonId($subject);
        $own = array_values(array_filter(VisibilityClass::cases(), static fn (VisibilityClass $class): bool => in_array(Relationship::Own, $class->listVisibleThrough(), true)));
        $answers = [];
        foreach ($personIds as $personId) {
            $answers[$personId] = $subjectPerson !== null && $subjectPerson->value === $personId ? $own : [];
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
    public function checkAllRecords(Caller $caller, Permission $permission): true|Refusal
    {
        $result = $this->checkGrantForAllRecordsUnstamped($caller, $permission);
        if ($result === true && $caller->personId !== null) {
            $this->uses->stamp($caller->personId, $this->getCallerGrants($caller)->listGrantsFor($permission));
        }

        return $result;
    }

    /**
     * The records of a list the caller holds the permission for, by a live role or a key's grant for every
     * record, or through the relationship `instructor` with the roles' powers live, as {@see checkRecord()}
     * answers each of them there. No holding is stamped, since showing whether an action is offered is no
     * use of a role (PRM-8), and who teaches the records is asked once for the list. It answers for sessions
     * alone: it asks neither a limited holding nor what a record tells of a person, which a session needs
     * neither of, so a record of another type is a fault of the code.
     *
     * @template TRecord of InstructedRecord
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  list<TRecord>  $records  The records, each a session.
     * @return list<TRecord>
     *
     * @throws \LogicException When a record is not a session.
     */
    #[\Override]
    public function listGranted(Caller $caller, Permission $permission, array $records): array
    {
        return $this->listGrantedByPermission($caller, [$permission], $records)[$permission->value];
    }

    /**
     * The records of a list the caller holds each of some permissions for, as {@see listGranted()} answers
     * each, with who teaches the records asked at most once for them all.
     *
     * @template TRecord of InstructedRecord
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Permission>  $permissions  The permissions.
     * @param  list<TRecord>  $records  The records, each a session.
     * @return array<string, list<TRecord>> By each permission's value.
     *
     * @throws \LogicException When a record is not a session.
     */
    #[\Override]
    public function listGrantedByPermission(Caller $caller, array $permissions, array $records): array
    {
        foreach ($records as $record) {
            if (! $record instanceof Session) {
                throw new \LogicException('Whether an action is offered is answered for events alone, never for a '.$record::class.'.');
            }
        }
        $taught = null;
        $answers = [];
        foreach ($permissions as $permission) {
            if ($records === [] || $this->checkGrantForAllRecordsUnstamped($caller, $permission) === true) {
                $answers[$permission->value] = $records;

                continue;
            }
            if (! in_array(Relationship::Instructor, self::twinThrough($permission), true) || ! self::cameWithToken($caller) || $caller->personId === null
                || self::isAuthorizedForItsSubjectAlone($caller) || self::withinScope($caller, [Relationship::Instructor]) === [] || ! $this->powers->isLive($caller)) {
                $answers[$permission->value] = [];

                continue;
            }
            if ($taught === null) {
                $person = $this->callerPerson($caller);
                $taught = $person === null ? [] : $this->teaching->listTaught($person->id, array_map(static fn (InstructedRecord $record): int => $record->instructedSessionKey(), $records));
            }
            $answers[$permission->value] = array_values(array_filter($records, static fn (InstructedRecord $record): bool => in_array($record->instructedSessionKey(), $taught, true)));
        }

        return $answers;
    }

    /**
     * The rows of a list the caller reaches by its permission ({@see RowsAuthorization}): every row where they hold
     * it for every record, as {@see checkAllRecords()} answers and stamps; otherwise, with a token and
     * the roles' powers live, the ids each limit names, and for a program's limit the students of that
     * program, only while the caller is on its list of instructors now, as one read for each such program
     * (PRM-5); and the caller's own rows where the mine twin is built in for its holder. Nothing beyond what
     * {@see checkAllRecords()} stamps is stamped, since a list asks no record.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $every  The list's permission for every record.
     * @param  ?Permission  $mine  The list's mine twin, where its rows of the caller's own are given by it; null for none.
     */
    #[\Override]
    public function getRowsAuthorization(Caller $caller, Permission $every, ?Permission $mine = null): RowsAuthorization
    {
        if ($this->checkAllRecords($caller, $every) === true) {
            return RowsAuthorization::every();
        }
        if (! self::cameWithToken($caller) || $caller->personId === null) {
            return RowsAuthorization::none();
        }
        $holder = $this->callerPerson($caller);
        if ($holder === null) {
            return RowsAuthorization::none();
        }
        $own = $mine !== null && in_array('own', $mine->builtInFor(), true) ? [$holder->id] : [];
        if (! $this->powers->isLive($caller) || self::isAuthorizedForItsSubjectAlone($caller)) {
            return RowsAuthorization::limited([], [], $own);
        }
        $limits = [];
        $programs = [];
        foreach ($this->getCallerGrants($caller)->listLimitedGrants($every) as $permissionGrant) {
            if ($permissionGrant->limit->type === HoldingLimitType::Program) {
                $programs[] = $permissionGrant->limit->recordId;
            } else {
                $limits[$permissionGrant->limit->type->value][] = $permissionGrant->limit->recordId;
            }
        }
        $limits = array_map(static fn (array $ids): array => array_values(array_unique($ids)), $limits);
        $students = [];
        if ($programs !== []) {
            $listedOn = $this->listedOn($caller);
            // Only an instructor on the program's list, counting now, reaches its students by its limit (PRM-5).
            foreach (Program::query()->whereIn('public_id', array_values(array_unique($programs)))->orderBy('id')->pluck('id')->all() as $programKey) {
                if (in_array((int) $programKey, $listedOn, true)) {
                    $set = $this->students->getStudents($holder->id, (int) $programKey);
                    $people = array_values(Person::query()->whereIn('id', $set->candidates)->where('id', '<>', $holder->id)->orderBy('id')->get()->all());
                    $students[(int) $programKey] = array_map(static fn (Person $student): int => $student->id, $set->kept($people));
                }
            }
        }

        return RowsAuthorization::limited($limits, $students, $own);
    }

    /**
     * Which records of a type the caller's limited holdings reach by the permission: null where the
     * caller holds it for every record, as {@see checkAllRecords()} answers; otherwise the public
     * ids the limits of that type name, each once, in the order the holdings were read, and none where
     * the roles' powers are not live. A list keeps to these, and asking stamps nothing beyond what
     * {@see checkAllRecords()} stamps.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  HoldingLimitType  $type  The type of record the limits name.
     * @return ?list<string>
     */
    #[\Override]
    public function listLimitedRecordIds(Caller $caller, Permission $permission, HoldingLimitType $type): ?array
    {
        if ($this->checkAllRecords($caller, $permission) === true) {
            return null;
        }
        if (! self::cameWithToken($caller) || $caller->personId === null || ! $this->powers->isLive($caller)) {
            return [];
        }
        $ids = [];
        foreach ($this->getCallerGrants($caller)->listLimitedGrants($permission) as $permissionGrant) {
            if ($permissionGrant->limit->type === $type) {
                $ids[] = $permissionGrant->limit->recordId;
            }
        }

        return array_values(array_unique($ids));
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
    public function recordShown(Caller $caller, PublicId $personId, array $classes): void
    {
        $own = $caller->personId;
        if ($own === null || $own->equals($personId) || $classes === [] || ! $this->powers->isLive($caller)) {
            return;
        }
        $held = $this->getCallerGrants($caller);
        $grants = [];
        foreach ($classes as $class) {
            array_push($grants, ...$held->listGrantsFor($class->getVisibilityPermission()));
        }
        if ($grants !== []) {
            $this->uses->stamp($own, GrantRef::distinct($grants));
        }
    }

    /**
     * Whether the caller holds the permission for every record, as {@see checkAllRecords()}
     * answers, without stamping a role as used.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     */
    private function checkGrantForAllRecordsUnstamped(Caller $caller, Permission $permission): true|Refusal
    {
        if (! self::cameWithToken($caller)) {
            return $this->isKeyGranted($caller, $permission) ? true : StandardRefusals::permissionMissing($permission);
        }
        if ($caller->personId === null) {
            return StandardRefusals::permissionMissing($permission);
        }
        $held = $this->getCallerGrants($caller);
        $byStatus = fn (): bool => ! self::standingOwnAlone($permission) && $this->inGoodStanding($caller, $permission);
        if (! $held->isGranted($permission)) {
            return $byStatus() ? true : StandardRefusals::permissionMissing($permission);
        }
        if (! $this->powers->isLive($caller)) {
            return $byStatus() ? true : self::secondFactorNeeded($permission);
        }

        return true;
    }

    /**
     * What the caller's roles and certifications give, live or not: nothing for a token whose scope carries
     * no roles.
     *
     * @param  Caller  $caller  A caller with a person's token.
     */
    private function getCallerGrants(Caller $caller): PersonGrants
    {
        $personId = $caller->personId;
        if (! self::carriesRoles($caller) || $personId === null) {
            return PersonGrants::none();
        }

        return $this->memo->remember($caller, function () use ($caller): PersonGrants {
            $person = $this->callerPerson($caller);

            return $person === null ? PersonGrants::none() : $this->grants->of($person->id);
        });
    }

    /**
     * Whether a key calling alone holds the permission: one a role can give, given to it and held now, or,
     * for a key that holds the global admin permission, any of them but those of a fixed shape's own, as a
     * person who holds it does (PRM-3).
     * A permission no role gives, held only through a relationship or by being in good standing, no key
     * holds, since no maker holds it for every record (PRM-12).
     * A key that holds its permissions at one event alone holds one an instructor of a class holds over it
     * at that event and nowhere else ({@see isGrantedByKeyAtAnSession()}), and every other one for every record, as
     * any key does (HW-11): a pointed check-in tablet checks people in to its class alone, and makes a
     * signature request for anyone.
     *
     * @param  Caller  $caller  A caller with no token.
     * @param  Permission  $permission  The permission.
     */
    private function isKeyGranted(Caller $caller, Permission $permission): bool
    {
        return self::isGrantedByKey($this->keyGrantOnce($caller), $permission);
    }

    /**
     * Whether a key that calls alone holds a permission at one event alone, the event its hardware reaches
     * now or none (HW-11), where the permission is one an instructor of a class holds over it: the step for
     * the operation lets it on, and the step for each record asks which event the record is of
     * ({@see isPointedAt()}). A path that names no record is then asked for every record, which such a key
     * never holds.
     *
     * @param  \Closure(): KeyGrant  $keyGrant  What the key holds, read when first asked.
     * @param  Permission  $permission  The permission.
     */
    private static function isGrantedByKeyAtAnSession(\Closure $keyGrant, Permission $permission): bool
    {
        if (! in_array(Relationship::Instructor, self::twinThrough($permission), true)) {
            return false;
        }
        $held = $keyGrant();

        return ! $held->everyRecord && in_array($permission, $held->granted, true);
    }

    /**
     * Whether a key holds the permission for every record, as {@see isKeyGranted()} says, from what it holds.
     *
     * @param  \Closure(): KeyGrant  $keyGrant  What the key holds, read when first asked.
     * @param  Permission  $permission  The permission.
     */
    private static function isGrantedByKey(\Closure $keyGrant, Permission $permission): bool
    {
        // A permission given only within a limit gives a key, which holds every record or none, nothing.
        if ($permission->isGrantedOnlyWithinLimit() || ! $permission->isGrantable()) {
            return false;
        }
        $held = $keyGrant();
        // A key that holds its shape at one event alone holds what an instructor holds over a class at that
        // session alone, and so not for every record (HW-11).
        if (! $held->everyRecord && in_array(Relationship::Instructor, self::twinThrough($permission), true)) {
            return false;
        }
        if (in_array($permission, $held->granted, true)) {
            return true;
        }

        // Global admin gives a key no permission of a fixed shape: only a frontend's own key states the
        // caller's address or passes on a sign-in (SEC-54, API-17), and a key of fixed shape is its shape alone.
        return in_array(Permission::SystemGlobalAdmin, $held->granted, true) && ! IntegrationKeyType::ownToAFixedShape($permission);
    }

    /**
     * Whether a key calling alone may use an operation that requires the permission, before any record is
     * named, the one answer {@see checkOperationKey()} and {@see KeyOperationAuthorization()} give it: a key that sets
     * a listable field of everyone's sets a program's fields, and otherwise it holds the permission for every
     * record, or at the one session its hardware reaches, or, where whoever manages agreements or a steward of
     * certifications is given the permission, holds what gives that.
     *
     * @param  \Closure(): KeyGrant  $keyGrant  What the key holds, read when first asked.
     * @param  Permission  $permission  What the operation requires.
     */
    private static function keyAloneMay(\Closure $keyGrant, Permission $permission): bool
    {
        if ($permission === Permission::MembersProgramFieldEdit) {
            foreach (array_unique(array_map(static fn (InstructorEditableField $field): string => $field->ownSetPermission()->value, InstructorEditableField::cases())) as $own) {
                if (self::isGrantedByKey($keyGrant, Permission::from($own))) {
                    return true;
                }
            }
        }
        $through = self::through($permission);

        return self::isGrantedByKey($keyGrant, $permission) || self::isGrantedByKeyAtAnSession($keyGrant, $permission)
            || (in_array(Relationship::AgreementManager, $through, true) && self::isGrantedByKey($keyGrant, Permission::MessagesDocumentSigningEdit))
            || (in_array(Relationship::CertificationSteward, $through, true) && self::isGrantedByKey($keyGrant, Permission::CertificationsCertificationEdit));
    }

    /**
     * What a caller's key holds, read once when first asked; nothing for a caller with no key.
     *
     * @param  Caller  $caller  Who is calling.
     * @return \Closure(): KeyGrant
     */
    private function keyGrantOnce(Caller $caller): \Closure
    {
        $read = null;
        $keyId = $caller->integrationKeyId;

        return function () use (&$read, $keyId): KeyGrant {
            return $read ??= $keyId === null ? KeyGrant::everyRecord([]) : $this->keys->getGrant($keyId);
        };
    }

    /**
     * The caller's person, where one stands for the caller, read once for the caller's life ({@see PeopleMemo}).
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function callerPerson(Caller $caller): ?Person
    {
        $personId = $caller->personId;

        return $personId === null ? null : $this->peopleKept->caller($caller, fn (): ?Person => $this->people->find($personId->value));
    }

    /**
     * A person a record is about, by row key, read once for the caller's life ({@see PeopleMemo}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  int  $key  The person's row key.
     */
    private function personByKey(Caller $caller, int $key): ?Person
    {
        return $this->peopleKept->person($caller, $key, static fn (): ?Person => Person::query()->whereKey($key)->first());
    }

    /**
     * The relationships of PRM-15 between the caller's person and another person: none where no person
     * stands for the caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $subject  The other person.
     * @return list<Relationship>
     */
    private function betweenCaller(Caller $caller, Person $subject): array
    {
        $person = $this->callerPerson($caller);

        return $person === null ? [] : $this->relationships->getRelationships($person, $subject);
    }

    /**
     * The relationships between the caller's person and a record. A membership that covers a household is
     * the household's account, so the caller's relationships to it are theirs to the household's present
     * payer, and not to the holder it was made with: after a change of payer only the new payer holds it
     * as their own, and the other adults reach it as adults of the household (PRM-15, MEM-2, R207). A
     * membership's payer, the household's present one or the one it names, reaches it, and an invitation to
     * it, as its payer as well, which alone gives what is the payer's to do, such as changing who is on the plan.
     * A record billed to a person of its own ({@see RecordPaidByPerson}), such as a recurring item, is
     * reached by that person as its payer, whether or not they are related to its person now (SVC-8).
     *
     * The relationships `audience` and `scopeSubject` are worked out only where the permission is given
     * through them, since each asks more of the records.
     *
     * A token that names no person holds no relationship to anyone, and can reach only its subject.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?PublicId  $personId  The caller's person; null for a token that names none.
     * @param  object  $record  The record.
     * @param  list<Relationship>  $through  The relationships the permission is given through.
     * @param  InstructorAuthorization  $authorization  How far the relationship `instructor` reaches for the permission ({@see teaches()}).
     * @return list<Relationship>
     */
    private function relationshipsTo(Caller $caller, ?PublicId $personId, object $record, array $through, InstructorAuthorization $authorization = InstructorAuthorization::Teaching): array
    {
        if ($personId === null) {
            return in_array(Relationship::ScopeSubject, $through, true) ? $this->subjectRelationship($caller, $record) : [];
        }
        $found = [];
        if ($record instanceof Person) {
            $found = $this->betweenCaller($caller, $record);
        } elseif ($record instanceof Household) {
            $found = $this->relationshipsToHousehold($caller, $personId, $record, self::isAuthorizedForOthers($caller));
        } elseif ($record instanceof Membership || $record instanceof MembershipInvitation) {
            $membership = $record instanceof Membership ? $record : Membership::query()->whereKey($record->membership_id)->first();
            $found = $membership === null ? [] : $this->relationshipsToMembership($caller, $personId, $membership);
        } elseif ($record instanceof RecordOfPerson) {
            $subject = $this->personByKey($caller, $record->personKey());
            $found = $subject === null ? [] : $this->betweenCaller($caller, $subject);
            if ($record instanceof RecordPaidByPerson && ! in_array(Relationship::Payer, $found, true)
                && $this->personByKey($caller, $record->payerKey())?->public_id === $personId->value) {
                $found[] = Relationship::Payer;
            }
            if ($record instanceof RecordRegisteredByPerson && in_array(Relationship::Registrar, $through, true) && $record->registrarKey() !== null
                && $this->personByKey($caller, $record->registrarKey())?->public_id === $personId->value) {
                $found[] = Relationship::Registrar;
            }
        }
        if ($this->sharedRoles($caller, $record) !== [] && $this->powers->isLive($caller)) {
            $found[] = Relationship::TaskListRole;
        }
        if (in_array(Relationship::Instructor, $through, true) && $this->powers->isLive($caller) && $this->teaches($caller, $record, $authorization)) {
            $found[] = Relationship::Instructor;
        }
        if (in_array(Relationship::ProgramInstructor, $through, true) && $this->powers->isLive($caller) && $this->teachesProgram($caller, $record)) {
            $found[] = Relationship::ProgramInstructor;
        }
        if (in_array(Relationship::Student, $through, true) && $record instanceof Person && $this->powers->isLive($caller) && $this->isStudent($caller, $record)) {
            $found[] = Relationship::Student;
        }
        if (in_array(Relationship::AgreementManager, $through, true) && self::mustBeSigned($record) && $this->checkGrantForAllRecordsUnstamped($caller, Permission::MessagesDocumentSigningEdit) === true) {
            $found[] = Relationship::AgreementManager;
        }
        if (in_array(Relationship::CertificationSteward, $through, true) && ! self::mustBeSigned($record) && $this->getStewardAuthorization($caller, $record) === true) {
            $found[] = Relationship::CertificationSteward;
        }
        if (in_array(Relationship::Audience, $through, true) && $record instanceof AudienceRecord && $this->inAudience($caller, $record)) {
            $found[] = Relationship::Audience;
        }
        if (in_array(Relationship::ScopeSubject, $through, true)) {
            $found = [...$found, ...$this->subjectRelationship($caller, $record)];
        }

        return $found;
    }

    /**
     * The relationships between the caller's person and a membership: theirs to the person it is answered as,
     * the household's present payer where it covers one, and `payer` where the caller pays for it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The caller's person.
     * @param  Membership  $membership  The membership.
     * @return list<Relationship>
     */
    private function relationshipsToMembership(Caller $caller, PublicId $personId, Membership $membership): array
    {
        $household = $membership->household_id === null ? null : Household::query()->whereKey($membership->household_id)->first();
        if ($membership->household_id !== null && $household === null) {
            return [];
        }
        $holder = $household === null ? $this->personByKey($caller, $membership->person_id) : $this->households->getPayer($household);
        $payer = $household === null ? $this->personByKey($caller, $membership->payer_person_id) : $holder;
        $found = $holder === null ? [] : $this->betweenCaller($caller, $holder);
        if ($payer?->public_id === $personId->value && ! in_array(Relationship::Payer, $found, true)) {
            $found[] = Relationship::Payer;
        }

        return $found;
    }

    /**
     * Whether the caller's person is in the set a record is for, now: always, for a record for every
     * person signed in, where the person is on record. A document's set is read while what it follows can
     * still be renewed (CNT-7: a certification's holders read its document while their holding is current,
     * due for renewal or expired), and with the document itself where the set follows it (CNT-1: the people
     * registered for a session of a program it goes with), and every other record's as the set plainly stands.
     *
     * @param  Caller  $caller  Who is calling, with a person.
     * @param  AudienceRecord  $record  The record.
     */
    private function inAudience(Caller $caller, AudienceRecord $record): bool
    {
        $person = $this->callerPerson($caller);
        $audience = $record->audience();
        if ($person === null || $audience === null) {
            return $person !== null;
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        if (! $record instanceof AudienceWhileRenewableRecord) {
            return $this->sets->contains($audience, $person, $now);
        }
        $document = $record->audienceDocument();

        return $document === null ? $this->sets->containsWhileRenewable($audience, $person, $now) : $this->sets->containsForDocument($audience, $person, $document, $now);
    }

    /**
     * `scopeSubject`, where the caller's token was issued for the record or for one it is under: the record
     * itself, a record that says it is under it, or one the subject's own part says is.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     * @return list<Relationship>
     */
    private function subjectRelationship(Caller $caller, object $record): array
    {
        if (! self::isAuthorizedForItsSubjectAlone($caller)) {
            return [];
        }
        $subject = $this->subjects->getSubject($caller);
        if ($subject === null) {
            return [];
        }
        $under = ($record instanceof Model && $subject->is($record))
            || ($record instanceof ScopedRecord && $record->isUnder($subject))
            || $this->underSubjects->isUnder($record, $subject);

        return $under ? [Relationship::ScopeSubject] : [];
    }

    /**
     * The relationships between the caller's person and a household: another adult of it, as the caller
     * holds that to its other people; payer where the caller is its payer, whoever else is on it, so a
     * payer alone in it still adds the first person; and `own` where the caller is one of its people,
     * which the people part answers as a household relationship to the others or as being its payer. A
     * guardian's reach to one of its people reaches nothing of it. A credential that reaches nobody
     * else reaches it as its payer's own account alone.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The caller's person.
     * @param  Household  $household  The household.
     * @param  bool  $authorizedForOthers  Whether the caller's credential reaches other people's records.
     * @return list<Relationship>
     */
    private function relationshipsToHousehold(Caller $caller, PublicId $personId, Household $household, bool $authorizedForOthers): array
    {
        $found = [];
        $isMember = false;
        $onAccount = false;
        foreach ($this->households->getPeople($household) as $member) {
            if ($member->public_id === $personId->value) {
                $isMember = true;

                continue;
            }
            foreach ($this->betweenCaller($caller, $member) as $relationship) {
                if (in_array($relationship, [Relationship::Payer, Relationship::HouseholdAdult], true)) {
                    $found[] = $relationship;
                }
                $onAccount = $onAccount || $relationship === Relationship::HouseholdUnder18;
            }
        }
        $isPayer = $this->households->getPayer($household)->public_id === $personId->value;
        if ($isPayer && ! in_array(Relationship::Payer, $found, true)) {
            $found[] = Relationship::Payer;
        }
        if ($isMember && (($authorizedForOthers && ($found !== [] || $onAccount)) || $isPayer)) {
            $found[] = Relationship::Own;
        }

        return $found;
    }

    /**
     * The relationships a caller's credential lets count: all of them; `scopeSubject` alone for a token
     * issued for one record; or, for another token whose scope reaches nobody else, `own`, and `audience`
     * to a record for every person signed in, which asks nothing of whom the person is.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Relationship>  $relationships  The relationships on record.
     * @param  bool  $forEveryPerson  Whether the record is for every person signed in ({@see AudienceRecord}).
     * @return list<Relationship>
     */
    private static function withinScope(Caller $caller, array $relationships, bool $forEveryPerson = false): array
    {
        if (self::isAuthorizedForOthers($caller)) {
            return array_values(array_filter($relationships, static fn (Relationship $relationship): bool => $relationship !== Relationship::ScopeSubject));
        }
        if (self::isAuthorizedForItsSubjectAlone($caller)) {
            return array_values(array_filter($relationships, static fn (Relationship $relationship): bool => $relationship === Relationship::ScopeSubject));
        }

        return array_values(array_filter($relationships, static fn (Relationship $relationship): bool => $relationship === Relationship::Own
            || ($forEveryPerson && $relationship === Relationship::Audience)));
    }

    /**
     * Whether the caller's token was issued for one record and reaches it alone: every one of its scopes
     * is such a scope.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private static function isAuthorizedForItsSubjectAlone(Caller $caller): bool
    {
        return $caller->scopes !== [] && array_filter($caller->scopes, static fn (TokenScope $scope): bool => ! $scope->issuedForOneRecord()) === [];
    }

    /**
     * The relationships that give a key: those its operations name, for a mine key; none for an every-record key,
     * which a role, a certification, a key's grant or good standing gives (PRM-15).
     *
     * @param  Permission  $permission  The key.
     * @return list<Relationship>
     */
    private static function through(Permission $permission): array
    {
        return $permission->builtInRelationships();
    }

    /**
     * The relationships of a resource's mine key, read for one of its keys: a mine key's own, or an every-record
     * key's mine twin's. The rules that follow a record whoever reaches it read them: a document that must be
     * signed, which only an agreement's manager writes; a record a certification's steward writes; and an event
     * an instructor of the class holds a permission over, as a pointed check-in tablet's key holds it there.
     *
     * @param  Permission  $permission  The key.
     * @return list<Relationship>
     */
    private static function twinThrough(Permission $permission): array
    {
        return ($permission->isMine() ? $permission : ($permission->mine() ?? $permission))->builtInRelationships();
    }

    /**
     * Whether good standing gives the key for the caller's own record alone: a mine key built in for good
     * standing, as a member's own referrals (REF-1).
     *
     * @param  Permission  $permission  The key.
     */
    private static function standingOwnAlone(Permission $permission): bool
    {
        return $permission->isMine() && $permission->builtInForHolder(BuiltInHolder::GoodStanding->value);
    }

    /**
     * Whether a token came: a token always carries its scopes, and nothing else does, so a token that
     * names no person is a token all the same and never answered as a key alone.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private static function cameWithToken(Caller $caller): bool
    {
        return $caller->scopes !== [];
    }

    /**
     * Whether the caller's token carries its person's roles.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private static function carriesRoles(Caller $caller): bool
    {
        return array_filter($caller->scopes, static fn (TokenScope $scope): bool => $scope->carriesRoles()) !== [];
    }

    /**
     * Whether the caller's credential reaches other people's records: a key alone, or a token one of
     * whose scopes does.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private static function isAuthorizedForOthers(Caller $caller): bool
    {
        return $caller->scopes === [] || array_filter($caller->scopes, static fn (TokenScope $scope): bool => $scope->isAuthorizedForOthers()) !== [];
    }

    /**
     * The caller's roles that a record given to roles names, held with no limit: a limited holding never
     * counts as the role held.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     * @return list<Role>
     */
    private function sharedRoles(Caller $caller, object $record): array
    {
        if (! $record instanceof RoleAuthorizedRecord) {
            return [];
        }

        return array_values(array_filter($this->getCallerGrants($caller)->listWholeRoles(), static fn (Role $role): bool => in_array($role->id, $record->roleKeys(), true)));
    }

    /**
     * Whether the caller's person teaches the session a record is, or is under, with a token not issued for one
     * record, whether or not the powers are live: the relationship `instructor` holds where they are. Teaching
     * is a relationship and not a role, so a personal token without its person's admin work teaches too.
     *
     * The messages about a registration have a reach of their own (EVT-46): an instructor named on the class
     * reaches them until the session's time for messages passes, whatever its attendance, so the thread outlasts
     * the roster. Every other permission keeps the one rule of who teaches now.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     * @param  InstructorAuthorization  $authorization  How far the relationship reaches for the permission asked.
     */
    private function teaches(Caller $caller, object $record, InstructorAuthorization $authorization = InstructorAuthorization::Teaching): bool
    {
        if (! $record instanceof InstructedRecord || $caller->personId === null || self::isAuthorizedForItsSubjectAlone($caller)) {
            return false;
        }
        $person = $this->callerPerson($caller);
        if ($person === null) {
            return false;
        }

        return match ($authorization) {
            InstructorAuthorization::Messaging => $this->teaching->canMessage($person->id, $record->instructedSessionKey()),
            InstructorAuthorization::Teaching => $this->teaching->isSessionInstructor($person->id, $record->instructedSessionKey()),
        };
    }

    /**
     * The caller's students, for a list of people to keep to, by the rule {@see isStudent()} asks of one:
     * null for a caller who reaches nobody through `student`, a person who teaches no class now and is on
     * no program's list of instructors among them.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?int  $programKey  The program; null for every program.
     */
    #[\Override]
    public function getStudents(Caller $caller, ?int $programKey = null): StudentSet|Refusal|null
    {
        $person = $this->instructorReachingStudents($caller);
        if ($person === null) {
            return null;
        }
        if (! $this->powers->isLive($caller)) {
            return self::secondFactorNeededForStudents(Permission::MembersPersonListMineView);
        }

        $set = $this->students->getStudents($person->id, $programKey);
        // A caller is never their own student: they reach their own record as their own.
        $set->candidates->where('student.id', '<>', $person->id);

        return $set;
    }

    /**
     * Which of some people the caller reaches through `student` now: none for a credential that reaches
     * nobody through it, or while the roles' powers are not live.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Person>  $people  The people.
     * @return list<int>
     */
    #[\Override]
    public function listStudentsAmong(Caller $caller, array $people): array
    {
        // The caller is never their own student: their own record asks nothing of whom they teach.
        $people = array_values(array_filter($people, static fn (Person $one): bool => $caller->personId === null || $one->public_id !== $caller->personId->value));
        $person = $people === [] ? null : $this->instructorReachingStudents($caller);
        if ($person === null || ! $this->powers->isLive($caller)) {
            return [];
        }

        return $this->studentsOfPerson($caller, $person, array_map(static fn (Person $student): int => $student->id, $people));
    }

    /**
     * The caller's person where they may have students through `student`: their credential lets it count,
     * and they teach a class now or are on a program's list of instructors. Null for anyone else, a person
     * who teaches nothing among them, who has no students, and for a caller who holds the read of every
     * person already, whom `student` gives nothing more. Asked once for the caller's life ({@see StudentsMemo}),
     * and only where nothing else allows what is asked, so no other read makes a statement for it.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function instructorReachingStudents(Caller $caller): ?Person
    {
        return $this->studentsKept->instructor($caller, function () use ($caller): ?Person {
            // The relationship is a fallback: a caller whose roles already let them read every person is answered by those, and asks nothing of whom they teach.
            if ($this->checkGrantForAllRecordsUnstamped($caller, Permission::MembersPersonView) === true) {
                return null;
            }
            $person = $this->findCallerForStudent($caller);
            if ($person === null || (! $this->teaching->isInstructor($person) && $this->listedOn($caller) === [])) {
                return null;
            }

            return $person;
        });
    }

    /**
     * Whether a person is a student of the caller's person, their powers live or not, with a credential
     * through which `student` can hold: the programs part's answer ({@see ProgramStudents}), and nobody else's.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $person  The person.
     */
    private function isStudent(Caller $caller, Person $person): bool
    {
        if ($caller->personId !== null && $person->public_id === $caller->personId->value) {
            return false;
        }
        $instructor = $this->instructorReachingStudents($caller);

        return $instructor !== null && $this->studentsOfPerson($caller, $instructor, [$person->id]) !== [];
    }

    /**
     * Which of some people are students of the caller's person, asked of the programs part once for each
     * person in the caller's life ({@see StudentsMemo}); never the caller's person themselves.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $instructor  The caller's person.
     * @param  list<int>  $personKeys  The people's row keys.
     * @return list<int>
     */
    private function studentsOfPerson(Caller $caller, Person $instructor, array $personKeys): array
    {
        $asked = array_values(array_diff($personKeys, [$instructor->id]));
        $unknown = $this->studentsKept->unknown($caller, $asked);
        if ($unknown !== []) {
            $this->studentsKept->keep($caller, $unknown, $this->students->listStudents($instructor->id, $unknown));
        }

        return $this->studentsKept->students($caller, $asked);
    }

    /**
     * The caller's person, where their credential lets `student` count: a token that names a person and
     * reaches other people's records, never a key alone or a token issued for one record.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function findCallerForStudent(Caller $caller): ?Person
    {
        if (! self::cameWithToken($caller) || $caller->personId === null || self::isAuthorizedForItsSubjectAlone($caller) || ! self::isAuthorizedForOthers($caller)) {
            return null;
        }

        return $this->callerPerson($caller);
    }

    /**
     * Whether the caller's person is on the list of instructors of the program a record is, with a token not
     * issued for one record, whether or not the powers are live: the relationship `programInstructor` holds
     * where they are. The programs on whose list they are are read once for the caller ({@see ProgramListsMemo}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  object  $record  The record.
     */
    private function teachesProgram(Caller $caller, object $record): bool
    {
        if (! $record instanceof InstructedProgramRecord || $caller->personId === null || self::isAuthorizedForItsSubjectAlone($caller)) {
            return false;
        }

        return in_array($record->instructedProgramKey(), $this->listedOn($caller), true);
    }

    /**
     * The programs on whose list of instructors the caller's person is now, read once for the caller
     * ({@see ProgramListsMemo}); none for a caller with no person.
     *
     * @param  Caller  $caller  Who is calling.
     * @return list<int>
     */
    private function listedOn(Caller $caller): array
    {
        $personId = $caller->personId;
        if ($personId === null) {
            return [];
        }

        return $this->programLists->remember($caller, function () use ($caller): array {
            $person = $this->callerPerson($caller);

            return $person === null ? [] : $this->programInstructors->listPrograms($person->id);
        });
    }

    /**
     * The answer to a caller who is not a shared record's maker but holds the permission it is shared
     * with: they read it and do not change it, so the permission the operation needs is missing for it.
     *
     * @param  Permission  $permission  The permission the operation requires.
     */
    private static function sharedNotChanged(Permission $permission): Refusal
    {
        return new Refusal(
            RefusalCode::PermissionMissing,
            self::SHARED_NOT_CHANGED,
            'The record is shared with the caller to read; the operation requires the permission '.$permission->value.' for it, which only its maker holds.',
            permission: $permission,
        );
    }

    /**
     * The answer to a caller whose roles or certifications would give the permission but whose role's
     * powers are not live in this session (SEC-2, SEC-21).
     *
     * @param  Permission  $permission  The permission.
     */
    private static function secondFactorNeeded(Permission $permission): Refusal
    {
        return new Refusal(RefusalCode::SecondFactorNeeded, 'Verify with your second factor to use this role, or set one up on the security page if you have none.', "Only a role or a certification gives {$permission->value} here, and the role's powers are not live in this session.");
    }

    /**
     * The answer to a caller who teaches the class a record is, or is under, holds no role that gives the
     * permission there, and has no second factor live in this session (SEC-2): it names no role.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function secondFactorNeededToTeach(Permission $permission): Refusal
    {
        $what = match ($permission) {
            Permission::EventsSessionChangeRequestMineCreate, Permission::EventsSessionChangeRequestMineDelete, Permission::EventsSessionChangeRequestMineView => 'ask for a change to a class you teach',
            Permission::EventsTimeEntryMineEnd, Permission::EventsTimeEntryMineStart, Permission::EventsTimeEntryMineView => 'record or read the times of a class you teach',
            Permission::EventsWalkInCodeMineCreate => 'add a walk-in to an event you teach',
            Permission::EventsSessionLinkMineEdit => 'edit an event you teach',
            Permission::EventsSessionMineMessage => 'message the people registered for a class you teach',
            default => 'take attendance for a class you teach',
        };

        return new Refusal(RefusalCode::SecondFactorNeeded, "Verify with your second factor to {$what}, or set one up on the security page if you have none.", "The relationship instructor gives {$permission->value} here only while the second factor is live in this session.");
    }

    /**
     * The answer to a caller on the list of instructors of the program a record is, who holds no role that
     * gives the permission there, and has no second factor live in this session (SEC-2): it names no role.
     *
     * @param  Permission  $permission  The permission.
     */
    private static function secondFactorNeededToSchedule(Permission $permission): Refusal
    {
        $what = match ($permission) {
            Permission::EventsProgramInstructorMineEdit => 'mark yourself active or not active for a program you teach',
            Permission::EventsProgramTextMineEdit => 'edit a program you teach',
            default => 'schedule a class of a program you teach',
        };

        return new Refusal(RefusalCode::SecondFactorNeeded, "Verify with your second factor to {$what}, or set one up on the security page if you have none.", "The relationship programInstructor gives {$permission->value} here only while the second factor is live in this session.");
    }

    /**
     * The answer to a caller who reaches a person only as their student's instructor, and has no second
     * factor live in this session (SEC-2): it names no role.
     *
     * @param  Permission  $permission  The permission.
     */
    private static function secondFactorNeededForStudents(Permission $permission): Refusal
    {
        return new Refusal(RefusalCode::SecondFactorNeeded, self::SECOND_FACTOR_FOR_STUDENTS, "The relationship student gives {$permission->value} here only while the second factor is live in this session.");
    }

    /**
     * The answer to a caller outside the set of people a record is for, naming the set (CNT-2, R168): the
     * set and the plan or role it names in a field of their own, and the message names that plan or role
     * by its name where its part names it.
     *
     * @param  PeopleSetChoice  $audience  The set the record is for.
     */
    private function audienceExcludes(PeopleSetChoice $audience): Refusal
    {
        $words = match ($audience->key) {
            PeopleSetKey::OnPlan => 'members on the plan '.$this->names->shown('planId', (string) $audience->recordId),
            PeopleSetKey::RoleHolders => 'the holders of the role '.$this->names->shown('roleId', (string) $audience->recordId),
            PeopleSetKey::CertificationHolders => 'the holders of the certification '.$this->names->shown('certificationId', (string) $audience->recordId),
            PeopleSetKey::GoodStanding, PeopleSetKey::GoodStandingOrGrace, PeopleSetKey::SessionMembers, PeopleSetKey::SessionRegistrants, PeopleSetKey::Instructors, PeopleSetKey::CompletedProgram, PeopleSetKey::ProgramRegistrants => $audience->key->words(),
        };

        return new Refusal(RefusalCode::AudienceExcludes, "This is for {$words}.", "The record is for the set {$audience->key->value}, and the caller is not in it.", audience: $audience);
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
