<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Programs\RosterScope;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramRequiredCertification;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationReferences;
use App\Services\Certifications\Certifications;
use App\Services\Documents\AttachedDocuments;
use App\Services\Items\ListedItems;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Programs\EditableFieldItem;
use App\Support\Programs\NewProgram;
use App\Support\Programs\ProgramCertificationChoice;
use App\Support\Programs\ProgramChange;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Sessions\SessionAccess;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * A program's certifications (CERT-1, CERT-3, CERT-5, CERT-6, PRM-5): what it grants and
 * what it refreshes, which stay on the certification, and what it requires before registering, kept here.
 * It makes and changes a program together with what it grants, refreshes and requires, in one transaction, answers
 * the three lists a caller may see, and says which of those it requires a person does not hold.
 *
 * What it grants and what it refreshes are each set only by a caller who may also manage certifications, and what it requires by a
 * caller who may manage the program; each list is sent whole, each certification one the caller may reach.
 * One the program grants or refreshes already is kept when sent again and asks nothing more: only one newly named, or
 * one dropped, asks the permission to manage it. One on the list the caller may not reach is kept as it
 * is, since they never saw it. A program never
 * requires one it grants, and requires eight at most. A certification deleted grants nothing, is required
 * by no program and is answered in no list. Whether a person holds what a program requires is worked out each time
 * from their holdings (P6): a holding current or due for renewal counts, and one expired, lapsed or
 * revoked does not (CERT-6).
 */
final readonly class ProgramCertifications
{
    /** The field of the certifications a program grants. */
    public const string GRANTED = 'grantedCertificationIds';

    /** The field of the certifications a program refreshes. */
    public const string REFRESHED = 'refreshedCertificationIds';

    /** The field of the certifications a program requires before registering. */
    public const string REQUIRED = 'requiredCertificationIds';

    /** The most certifications a program requires. */
    public const int MOST_REQUIRED = 8;

    /** The most certifications a program grants, and the most it refreshes, not counting those deleted. */
    public const int MOST_GRANTED = 25;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a making or a change runs in. Its default connection is asked at each call.
     * @param  Programs  $programs  Makes and changes the program.
     * @param  Certifications  $certifications  Sets which program grants each.
     * @param  CertificationReferences  $references  Each certification named, reached and taken for update.
     * @param  Authorizer  $permissions  Whether the caller may manage certifications, and reaches one.
     * @param  CertificationHoldings  $holdings  Which a person holds that count.
     * @param  ProgramEditableFieldChecks  $editableChecks  Whether the caller may send a list of the fields instructors may set.
     * @param  ProgramEditableFields  $editable  Writes that list.
     * @param  AttachedDocuments  $documents  Checks and writes the documents it carries.
     * @param  ListedItems  $items  Checks and writes the Store items it lists.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Programs $programs,
        private Certifications $certifications,
        private CertificationReferences $references,
        private Authorizer $permissions,
        private CertificationHoldings $holdings,
        private ProgramEditableFieldChecks $editableChecks,
        private ProgramEditableFields $editable,
        private AttachedDocuments $documents,
        private ListedItems $items,
    ) {}

    /**
     * Make a program with what it grants and requires. The caller has its actor set.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  NewProgram  $program  Its facts.
     * @param  ?SessionAccess  $access  What a session's registrations open, its places found; null for what a new arrangement starts with.
     * @param  ?list<string>  $grantedIds  The certifications it grants, as sent; null where not sent.
     * @param  ?list<string>  $requiredIds  The certifications it requires before registering, as sent; null where not sent.
     * @param  ?list<EditableFieldItem>  $editableFields  The fields its instructors may set for its students, as sent; null where not sent.
     * @param  ?list<string>  $itemIds  The Store items it lists, whole, in order, as sent; null where not sent (EVT-45).
     * @param  ?list<string>  $refreshedIds  The certifications it refreshes, as sent; null where not sent.
     * @param  ?list<string>  $documentIds  The documents it carries, in order, as sent; null where not sent.
     * @return Program|Refusal What {@see choose()} refuses, what {@see scopeRefusal()} refuses, what {@see ProgramEditableFieldChecks::checked()} refuses,
     *                         what {@see ListedItems::checked()} refuses, what {@see Programs::create()} refuses, or what {@see AttachedDocuments::checked()}
     *                         or {@see AttachedDocuments::setOnProgram()} refuses after the program is made, which the operation's transaction takes back.
     */
    public function create(Caller $caller, NewProgram $program, ?SessionAccess $access, ?array $grantedIds, ?array $requiredIds, ?array $editableFields = null, ?array $itemIds = null, ?array $refreshedIds = null, ?array $documentIds = null): Program|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $program, $access, $grantedIds, $requiredIds, $editableFields, $itemIds, $refreshedIds, $documentIds): Program|Refusal {
            $choice = $this->choose($caller, null, $grantedIds, $requiredIds, $refreshedIds);
            if ($choice instanceof Refusal) {
                return $choice;
            }
            $scope = $this->scopeRefusal($caller, null, $program->rosterScope, $choice);
            if ($scope !== null) {
                return $scope;
            }
            $editable = $editableFields === null ? null : $this->editableChecks->checked($caller, null, $editableFields);
            if ($editable instanceof Refusal) {
                return $editable;
            }
            $items = $itemIds === null ? null : $this->items->checked($itemIds);
            if ($items instanceof Refusal) {
                return $items;
            }
            $made = $this->programs->create($program, $access);
            if ($made instanceof Refusal) {
                return $made;
            }
            // The documents are judged as a change judges them, against the program just made, which carries none, and a
            // refusal answered here is rolled back with the program by the operation's transaction.
            $documents = $documentIds === null ? null : $this->documents->checked($caller, $documentIds, $made);
            if ($documents instanceof Refusal) {
                return $documents;
            }
            $this->set($made, $choice);
            if ($editable !== null) {
                $this->editable->set($made, $editable);
            }
            $carried = $documents === null ? null : $this->documents->setOnProgram($made, $documents);
            if ($carried !== null) {
                return $carried;
            }
            if ($items !== null) {
                $this->items->setOnProgram($made, $items);
            }

            return $made;
        });
    }

    /**
     * Change a program with what it grants and requires. The caller has its actor set.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Program  $program  The program the path named; it is given the stored values after the change.
     * @param  ProgramChange  $change  What changes of its facts.
     * @param  ?SessionAccess  $access  What a session's registrations open from now, its places found; null where not sent.
     * @param  ?list<string>  $grantedIds  The certifications it grants, as sent; null where not sent.
     * @param  ?list<string>  $requiredIds  The certifications it requires before registering, as sent; null where not sent.
     * @param  ?list<EditableFieldItem>  $editableFields  The fields its instructors may set for its students, whole, as sent; null where not sent.
     * @param  ?list<string>  $documentIds  The documents it carries, whole, in order, as sent; null where not sent.
     * @param  ?list<string>  $itemIds  The Store items it lists, whole, in order, as sent; null where not sent (EVT-45).
     * @param  ?list<string>  $refreshedIds  The certifications it refreshes, as sent; null where not sent.
     * @return Program|Refusal What {@see choose()} refuses, what {@see scopeRefusal()} refuses, what {@see ProgramEditableFieldChecks::checked()} refuses, what
     *                         {@see AttachedDocuments::checked()} or {@see ListedItems::checked()} refuses, or what {@see Programs::change()} refuses; nothing
     *                         of the change is made where any refuses.
     */
    public function change(Caller $caller, Program $program, ProgramChange $change, ?SessionAccess $access, ?array $grantedIds, ?array $requiredIds, ?array $editableFields = null, ?array $documentIds = null, ?array $itemIds = null, ?array $refreshedIds = null): Program|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $program, $change, $access, $grantedIds, $requiredIds, $editableFields, $documentIds, $itemIds, $refreshedIds): Program|Refusal {
            $choice = $this->choose($caller, $program, $grantedIds, $requiredIds, $refreshedIds);
            if ($choice instanceof Refusal) {
                return $choice;
            }
            $scope = $this->scopeRefusal($caller, $program, $change->rosterScope, $choice);
            if ($scope !== null) {
                return $scope;
            }
            $editable = $editableFields === null ? null : $this->editableChecks->checked($caller, $program, $editableFields);
            if ($editable instanceof Refusal) {
                return $editable;
            }
            $documents = $documentIds === null ? null : $this->documents->checked($caller, $documentIds, $program);
            if ($documents instanceof Refusal) {
                return $documents;
            }
            $items = $itemIds === null ? null : $this->items->checked($itemIds);
            if ($items instanceof Refusal) {
                return $items;
            }
            $changed = $this->programs->change($program, $change, $access);
            if ($changed instanceof Refusal) {
                return $changed;
            }
            $this->set($changed, $choice);
            if ($editable !== null) {
                $this->editable->set($changed, $editable);
            }
            $carried = $documents === null ? null : $this->documents->setOnProgram($changed, $documents);
            if ($carried !== null) {
                return $carried;
            }
            if ($items !== null) {
                $this->items->setOnProgram($changed, $items);
            }

            return $changed;
        });
    }

    /**
     * Set what a program requires before registering, by a part that asks no caller, such as the samples:
     * the list whole, each certification not deleted. The caller has its actor set.
     *
     * @param  Program  $program  The program.
     * @param  list<Certification>  $certifications  What it requires, at most eight, none it grants.
     *
     * @throws \LogicException For a certification deleted, one the program grants, or more than eight.
     */
    public function setRequired(Program $program, array $certifications): void
    {
        $keys = array_values(array_unique(array_map(static fn (Certification $certification): int => $certification->id, $certifications)));
        $deleted = array_filter($certifications, static fn (Certification $certification): bool => $certification->retired_at !== null);
        if ($deleted !== [] || count($keys) > self::MOST_REQUIRED || array_intersect($keys, $this->grantedKeys($program)) !== []) {
            throw new \LogicException('A program requires at most '.self::MOST_REQUIRED.' certifications in use, none it grants.');
        }
        $this->connections->connection()->transaction(fn (): null => $this->set($program, new ProgramCertificationChoice(null, [], [], $keys)));
    }

    /**
     * What a program will grant, refresh and require, each certification named found, reached and taken for
     * update, inside the caller's transaction.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?Program  $program  The program as it stands; null for one being made.
     * @param  ?list<string>  $grantedIds  The certifications it grants, as sent; null where not sent.
     * @param  ?list<string>  $requiredIds  The certifications it requires, as sent; null where not sent.
     * @param  ?list<string>  $refreshedIds  The certifications it refreshes, as sent; null where not sent.
     * @return ProgramCertificationChoice|Refusal A refusal: `permissionMissing` naming `grantedCertificationIds`
     *                                            or `refreshedCertificationIds` for a caller who may not manage
     *                                            certifications;
     *                                            `unknownReference` naming the field for a certification not
     *                                            found, deleted or not the caller's to reach; `invalidArgument`
     *                                            naming the field where the program would require one it
     *                                            grants, or more than eight, or would grant or refresh more than
     *                                            {@see MOST_GRANTED}; `certificationInUse` naming the
     *                                            field for one a program, this one or another, names for its teachers.
     */
    public function choose(Caller $caller, ?Program $program, ?array $grantedIds, ?array $requiredIds, ?array $refreshedIds = null): ProgramCertificationChoice|Refusal
    {
        $granted = $grantedIds === null ? null : $this->linked($caller, $program, $grantedIds, 'program_id', self::GRANTED, 'grants');
        if ($granted instanceof Refusal) {
            return $granted;
        }
        $refreshed = $refreshedIds === null ? null : $this->linked($caller, $program, $refreshedIds, 'refresher_program_id', self::REFRESHED, 'refreshes');
        if ($refreshed instanceof Refusal) {
            return $refreshed;
        }
        $required = null;
        if ($requiredIds !== null) {
            $named = $this->named($caller, Permission::CertificationsCertificationView, $requiredIds, self::REQUIRED);
            if ($named instanceof Refusal) {
                return $named;
            }
            $teachers = $this->forTeachers($named, self::REQUIRED);
            if ($teachers instanceof Refusal) {
                return $teachers;
            }
            $required = array_values(array_unique([...$named, ...($program === null ? [] : $this->unreached($caller, Permission::CertificationsCertificationView, $this->requiredKeys($program), $named))]));
            if (count($required) > self::MOST_REQUIRED) {
                return StandardRefusals::invalidArgument([self::REQUIRED => 'A program requires at most '.self::MOST_REQUIRED.' certifications.'], 'The program would require more than '.self::MOST_REQUIRED.' certifications.');
            }
        }
        $grants = $granted[0] ?? ($program === null ? [] : $this->grantedKeys($program));
        $requires = $required ?? ($program === null ? [] : $this->requiredKeys($program));
        if (array_intersect($grants, $requires) !== []) {
            return StandardRefusals::invalidArgument([$required !== null ? self::REQUIRED : self::GRANTED => 'A program does not require a certification it grants.'], 'A program may not require a certification it grants itself.');
        }

        return new ProgramCertificationChoice($granted[0] ?? null, $granted[1] ?? [], $granted[2] ?? [], $required, $refreshed[0] ?? null, $refreshed[1] ?? [], $refreshed[2] ?? []);
    }

    /**
     * What a program will grant or refresh, as one list sent whole: each certification named found, reached by
     * the permission to manage certifications and taken for update, each it links now kept as sent, asking
     * nothing more, and each the caller may not reach kept as it is.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?Program  $program  The program as it stands; null for one being made.
     * @param  list<string>  $ids  The certifications, as sent.
     * @param  'program_id'|'refresher_program_id'  $column  The certification's column that names the program.
     * @param  string  $field  The field that named them.
     * @param  string  $verb  What the program does to them, `grants` or `refreshes`, as a refusal says it.
     * @return array{0: list<int>, 1: list<int>, 2: list<int>}|Refusal The row keys it links from now, those newly
     *                                                                 named, and those dropped; or a refusal
     *                                                                 as {@see choose()} says.
     */
    private function linked(Caller $caller, ?Program $program, array $ids, string $column, string $field, string $verb): array|Refusal
    {
        $may = $this->permissions->checkOperation($caller, Permission::CertificationsCertificationEdit);
        if ($may instanceof Refusal) {
            return $may->code === RefusalCode::PermissionMissing ? new Refusal(
                RefusalCode::PermissionMissing,
                "You do not have permission to choose which certifications a program {$verb}.",
                'Sending '.$field.' requires the permission '.Permission::CertificationsCertificationEdit->value.', which the caller does not hold.',
                [$field => 'Needs the permission to manage certifications.'],
                permission: Permission::CertificationsCertificationEdit,
            ) : $may;
        }
        $now = $program === null ? [] : $this->linkedKeys($program, $column);
        $inUse = $program === null ? [] : $this->linkedInUse($program, $column);
        // One the program links today is kept as sent, asking nothing more: only a change asks to manage it.
        $named = $this->named($caller, Permission::CertificationsCertificationEdit, $ids, $field, $inUse);
        if ($named instanceof Refusal) {
            return $named;
        }
        $teachers = $this->forTeachers($named, $field);
        if ($teachers instanceof Refusal) {
            return $teachers;
        }
        $kept = $this->unreached($caller, Permission::CertificationsCertificationEdit, $now, $named);
        $linked = array_values(array_unique([...$named, ...$kept]));
        if (count(array_unique([...$named, ...array_intersect($kept, $inUse)])) > self::MOST_GRANTED) {
            return StandardRefusals::invalidArgument([$field => 'A program '.$verb.' at most '.self::MOST_GRANTED.' certifications.'], 'The program would '.($verb === 'grants' ? 'grant' : 'refresh').' more than '.self::MOST_GRANTED.' certifications.');
        }

        return [$linked, array_values(array_diff($named, $now)), array_values(array_diff($now, $linked))];
    }

    /**
     * Why a program may not take the roster scope sent (EVT-1): `notCompleted` gives its instructors the
     * names of members the caller must see too, so it asks the list of every person (PRM-7), and it asks
     * a program that grants a certification once the change is made, since completing is holding what it
     * grants. `registered`, and a scope not sent, ask nothing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?Program  $program  The program as it stands; null for one being made.
     * @param  ?RosterScope  $scope  The roster scope sent; null where none was.
     * @param  ProgramCertificationChoice  $choice  What it will grant, where that was sent.
     * @return ?Refusal A refusal with code `permissionMissing` naming `rosterScope` and the permission, or
     *                  `programGrantsNothing`; null where the scope may be taken.
     */
    private function scopeRefusal(Caller $caller, ?Program $program, ?RosterScope $scope, ProgramCertificationChoice $choice): ?Refusal
    {
        if ($scope !== RosterScope::NotCompleted) {
            return null;
        }
        $everyone = $this->permissions->checkAllRecords($caller, Permission::MembersPersonListView);
        if ($everyone !== true) {
            return $everyone->code === RefusalCode::PermissionMissing ? new Refusal(
                RefusalCode::PermissionMissing,
                'You do not have permission to show a program\'s instructors the members who have not completed it.',
                'Sending rosterScope notCompleted requires the permission '.Permission::MembersPersonListView->value.' for every person, which the caller does not hold.',
                ['rosterScope' => 'Needs the permission to list every person.'],
                permission: Permission::MembersPersonListView,
            ) : $everyone;
        }
        $grants = $choice->granted ?? ($program === null ? [] : $this->grantedKeys($program));
        if ($grants === [] || ! Certification::query()->whereIn('id', $grants)->whereNull('retired_at')->exists()) {
            return new Refusal(
                RefusalCode::ProgramGrantsNothing,
                'A program that grants no certification can\'t show its instructors members who have not completed it.',
                'rosterScope notCompleted asks a program that grants a certification not deleted, once the change is made.',
                ['rosterScope' => 'The program grants no certification.'],
            );
        }

        return null;
    }

    /**
     * The three lists of some programs, and the certification each names for its teachers, each certification
     * not deleted, by name, in a fixed number of statements. Each is a mention, given with the program to whoever
     * reads the program, whatever the caller may read of certifications (SEC-10).
     *
     * @param  list<Program>  $programs  The programs.
     * @param  Caller  $caller  Who is calling.
     * @return array<int, array{granted: list<Certification>, refreshed: list<Certification>, required: list<Certification>, teachers: ?Certification}> By the program's row key; `teachers` is null where the program names none, or names one deleted.
     */
    public function listsOf(array $programs, Caller $caller): array
    {
        $keys = array_map(static fn (Program $program): int => $program->id, $programs);
        $granted = [];
        $refreshed = [];
        $requiredOf = [];
        $teachers = [];
        foreach ($programs as $program) {
            if ($program->instructor_certification_id !== null) {
                $teachers[$program->id] = $program->instructor_certification_id;
            }
        }
        $teachersOf = [];
        if ($keys !== []) {
            $required = $this->requiredRows($keys);
            $query = Certification::query()->whereNull('retired_at')->where(static function (Builder $named) use ($keys, $required, $teachers): void {
                $named->whereIn('program_id', $keys)->orWhereIn('refresher_program_id', $keys)->orWhereIn('id', array_values(array_unique([...array_merge([], ...array_values($required)), ...array_values($teachers)])));
            });
            foreach ($query->orderBy('name')->orderBy('id')->get()->all() as $certification) {
                if ($certification->program_id !== null) {
                    $granted[$certification->program_id][] = $certification;
                }
                if ($certification->refresher_program_id !== null) {
                    $refreshed[$certification->refresher_program_id][] = $certification;
                }
                foreach ($required as $programKey => $certificationKeys) {
                    if (in_array($certification->id, $certificationKeys, true)) {
                        $requiredOf[$programKey][] = $certification;
                    }
                }
                foreach (array_keys($teachers, $certification->id, true) as $programKey) {
                    $teachersOf[$programKey] = $certification;
                }
            }
        }
        $lists = [];
        foreach ($keys as $key) {
            $lists[$key] = ['granted' => $granted[$key] ?? [], 'refreshed' => $refreshed[$key] ?? [], 'required' => $requiredOf[$key] ?? [], 'teachers' => $teachersOf[$key] ?? null];
        }

        return $lists;
    }

    /**
     * What some programs require before registering, each certification not deleted, by name, whoever asks:
     * the calendar names them to anyone who may register (CERT-5).
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<Certification>> By the program's row key; a program that requires none is left out.
     */
    public function requiredOf(array $programKeys): array
    {
        $rows = $this->requiredRows(array_values(array_unique($programKeys)));
        $wanted = array_values(array_unique(array_merge([], ...array_values($rows))));
        if ($wanted === []) {
            return [];
        }
        $certifications = Certification::query()->whereIn('id', $wanted)->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all();
        $required = [];
        foreach ($rows as $programKey => $keys) {
            foreach ($certifications as $certification) {
                if (in_array($certification->id, $keys, true)) {
                    $required[$programKey][] = $certification;
                }
            }
        }

        return $required;
    }

    /**
     * Which instructors of each of some classes do not hold their program's instructor certification in a
     * state that counts now (CERT-6, CERT-11): a class already scheduled keeps them, and its admin page
     * says so. In four statements for them all.
     *
     * @param  array<int, int>  $programOfSession  Each session's row key to its program's.
     * @param  array<int, list<Person>>  $taught  Each session's row key to who teaches it, in the order given.
     * @return array<int, list<PublicId>> By the session's row key, in the order given; a class all of whose instructors are certified, or whose program names no instructor certification, is left out.
     */
    public function notCertifiedToTeach(array $programOfSession, array $taught): array
    {
        $programKeys = array_values(array_unique(array_values($programOfSession)));
        $certificationOf = $programKeys === [] ? [] : Program::query()->whereIn('id', $programKeys)->whereNotNull('instructor_certification_id')->pluck('instructor_certification_id', 'id')->all();
        if ($certificationOf === []) {
            return [];
        }
        $people = [];
        foreach ($programOfSession as $classKey => $programKey) {
            if (isset($certificationOf[$programKey])) {
                foreach ($taught[$classKey] ?? [] as $person) {
                    $people[$person->id] = $person->id;
                }
            }
        }
        $counting = $this->holdings->countingOfEach(array_values($people), array_values(array_map('intval', array_unique(array_values($certificationOf)))));
        $not = [];
        foreach ($programOfSession as $classKey => $programKey) {
            $certificationKey = isset($certificationOf[$programKey]) ? (int) $certificationOf[$programKey] : null;
            foreach ($certificationKey === null ? [] : $taught[$classKey] ?? [] as $person) {
                if (! in_array($certificationKey, $counting[$person->id] ?? [], true)) {
                    $not[$classKey][] = $person->publicId();
                }
            }
        }

        return $not;
    }

    /**
     * What some programs grant on completing a session of them, each certification not deleted, by name,
     * whoever asks: the calendar names them beside what a class requires (CERT-3), in one statement.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<Certification>> By the program's row key; a program that grants none is left out.
     */
    public function grantedOf(array $programKeys): array
    {
        if ($programKeys === []) {
            return [];
        }
        $granted = [];
        foreach (Certification::query()->whereIn('program_id', array_values(array_unique($programKeys)))->whereNull('retired_at')->orderBy('name')->orderBy('id')->get()->all() as $certification) {
            if ($certification->program_id !== null) {
                $granted[$certification->program_id][] = $certification;
            }
        }

        return $granted;
    }

    /**
     * What a program requires that a person does not hold, current or due for renewal, by name; empty where
     * they hold all of it, or it requires none.
     *
     * @param  int  $programKey  The program's row key.
     * @param  Person  $person  The person, judged by their own holdings alone.
     * @return list<Certification>
     */
    public function missingFor(int $programKey, Person $person): array
    {
        return $this->missingOfEach([$programKey], $person)[$programKey] ?? [];
    }

    /**
     * What each of some programs requires that a person does not hold, as {@see missingFor()} answers it for
     * one, in the same statements for them all: whether a holding counts is judged of each certification
     * alone, so their holdings of everything the programs require are read once.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @param  Person  $person  The person, judged by their own holdings alone.
     * @return array<int, list<Certification>> By the program's row key; a program they lack nothing of is left out.
     */
    public function missingOfEach(array $programKeys, Person $person): array
    {
        return $this->missingOfEachFor($programKeys, [$person])[$person->id] ?? [];
    }

    /**
     * What each of some programs requires that each of some people does not hold, as {@see missingOfEach()}
     * answers it for one person, in the same statements for them all.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @param  list<Person>  $people  The people, each judged by their own holdings alone.
     * @return array<int, array<int, list<Certification>>> By the person's row key, then by the program's; a
     *                                                     program a person lacks nothing of is left out.
     */
    public function missingOfEachFor(array $programKeys, array $people): array
    {
        $required = $programKeys === [] || $people === [] ? [] : $this->requiredOf($programKeys);
        $wanted = array_values(array_unique(array_map(static fn (Certification $certification): int => $certification->id, array_merge([], ...array_values($required)))));
        if ($wanted === []) {
            return [];
        }
        $heldBy = $this->holdings->countingOfEach(array_map(static fn (Person $person): int => $person->id, $people), $wanted);
        $missing = [];
        foreach ($people as $person) {
            $held = $heldBy[$person->id] ?? [];
            foreach ($required as $programKey => $certifications) {
                $lacks = array_values(array_filter($certifications, static fn (Certification $certification): bool => ! in_array($certification->id, $held, true)));
                if ($lacks !== []) {
                    $missing[$person->id][$programKey] = $lacks;
                }
            }
        }

        return $missing;
    }

    /**
     * Write what was chosen, inside the caller's transaction.
     *
     * @param  Program  $program  The program, saved.
     * @param  ProgramCertificationChoice  $choice  What it grants and requires.
     */
    private function set(Program $program, ProgramCertificationChoice $choice): void
    {
        if ($choice->granted !== null) {
            // Only those newly named, each locked and the caller's to manage: one granted already is not written
            // again, so one another admin has just moved to another program is not moved back.
            $this->certifications->setGrantedByProgram($program->id, $choice->grantedNamed, $choice->grantedCleared);
        }
        if ($choice->refreshed !== null) {
            $this->certifications->setRefreshedByProgram($program->id, $choice->refreshedNamed, $choice->refreshedCleared);
        }
        if ($choice->required === null) {
            return;
        }
        $kept = [];
        foreach (ProgramRequiredCertification::query()->where('program_id', $program->id)->orderBy('id')->lockForUpdate()->get()->all() as $row) {
            if (! in_array($row->certification_id, $choice->required, true)) {
                $row->delete();

                continue;
            }
            $kept[$row->certification_id] = true;
        }
        foreach ($choice->required as $key) {
            if (! isset($kept[$key])) {
                (new ProgramRequiredCertification(['program_id' => $program->id, 'certification_id' => $key]))->save();
            }
        }
    }

    /**
     * Each certification named, not deleted, that the caller reaches by a permission, taken for update.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission the caller must hold for each.
     * @param  list<string>  $ids  The public ids as sent.
     * @param  string  $field  The field that named them.
     * @param  array<string, int>  $onListNow  Those on the program's list today, not deleted, by public id: each is
     *                                         taken as it is, asking no permission, since naming it changes nothing.
     * @return list<int>|Refusal The row keys, each once, in the order sent; a refusal with code
     *                           `unknownReference` naming the field, or `secondFactorNeeded`.
     */
    private function named(Caller $caller, Permission $permission, array $ids, string $field, array $onListNow = []): array|Refusal
    {
        $sorted = $ids;
        sort($sorted);
        $keys = [];
        foreach (array_values(array_unique($sorted)) as $id) {
            if (isset($onListNow[$id])) {
                $keys[$id] = $onListNow[$id];

                continue;
            }
            $certification = $this->references->certification($caller, $permission, $id, $field);
            if ($certification instanceof Refusal) {
                return $certification;
            }
            $keys[$id] = $certification->id;
        }
        $ordered = [];
        foreach ($ids as $id) {
            $ordered[] = $keys[$id];
        }

        return array_values(array_unique($ordered));
    }

    /**
     * The refusal of a list that names a certification a program names for its teachers, this program
     * among them, retired or not (CERT-11): a program never grants, refreshes or requires the certification
     * its own teachers or another program's hold. Null where it names none.
     *
     * @param  list<int>  $keys  The row keys named.
     * @param  string  $field  The field that named them.
     */
    private function forTeachers(array $keys, string $field): ?Refusal
    {
        foreach ($keys as $key) {
            if ($this->certifications->teachersProgramOf($key) !== null) {
                return Certifications::forTeachers($field);
            }
        }

        return null;
    }

    /**
     * Those of a program's list, not named, that the caller does not reach by a permission: kept as they are.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  list<int>  $current  The row keys on the list now.
     * @param  list<int>  $named  The row keys named.
     * @return list<int>
     */
    private function unreached(Caller $caller, Permission $permission, array $current, array $named): array
    {
        $kept = [];
        foreach ($this->certifications->byKeys(array_values(array_diff($current, $named))) as $key => $certification) {
            if ($this->permissions->checkRecord($caller, $permission, $certification) !== true) {
                $kept[] = $key;
            }
        }

        return $kept;
    }

    /**
     * The certifications a program grants now, by row key.
     *
     * @param  Program  $program  The program.
     * @return list<int>
     */
    private function grantedKeys(Program $program): array
    {
        return $this->linkedKeys($program, 'program_id');
    }

    /**
     * The certifications a program grants or refreshes now, by row key.
     *
     * @param  Program  $program  The program.
     * @param  'program_id'|'refresher_program_id'  $column  The certification's column that names the program.
     * @return list<int>
     */
    private function linkedKeys(Program $program, string $column): array
    {
        return array_values(Certification::query()->where($column, $program->id)->orderBy('id')->pluck('id')->map(static fn (mixed $key): int => (int) $key)->all());
    }

    /**
     * The certifications a program grants or refreshes now that are not deleted, by public id.
     *
     * @param  Program  $program  The program.
     * @param  'program_id'|'refresher_program_id'  $column  The certification's column that names the program.
     * @return array<string, int> The row key by the public id.
     */
    private function linkedInUse(Program $program, string $column): array
    {
        $keys = [];
        foreach (Certification::query()->where($column, $program->id)->whereNull('retired_at')->get(['id', 'public_id'])->all() as $certification) {
            $keys[$certification->public_id] = $certification->id;
        }

        return $keys;
    }

    /**
     * The certifications a program requires now, by row key.
     *
     * @param  Program  $program  The program.
     * @return list<int>
     */
    private function requiredKeys(Program $program): array
    {
        return $this->requiredRows([$program->id])[$program->id] ?? [];
    }

    /**
     * The rows of what some programs require, by program.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<int>> The certifications' row keys by the program's; a program that requires none is left out.
     */
    private function requiredRows(array $programKeys): array
    {
        $rows = [];
        if ($programKeys === []) {
            return $rows;
        }
        foreach (ProgramRequiredCertification::query()->whereIn('program_id', $programKeys)->orderBy('id')->get()->all() as $row) {
            $rows[$row->program_id][] = $row->certification_id;
        }

        return $rows;
    }
}
