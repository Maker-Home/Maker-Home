<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\LimitedReach;
use App\Contracts\Permissions\NeededByRoles;
use App\Contracts\Permissions\RecordReach;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Events\EventAudience;
use App\Enums\Permissions\GivenWithin;
use App\Enums\Permissions\HoldingType;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Certifications\CarriedPermission;
use App\Http\Resources\Certifications\Certification as CertificationAnswer;
use App\Http\Resources\Certifications\CertificationGrant as GrantAnswer;
use App\Http\Resources\Certifications\CertificationHolding as HoldingAnswer;
use App\Http\Resources\Certifications\CertificationNeededBy;
use App\Http\Resources\Certifications\CertificationRequiredBy;
use App\Http\Resources\Certifications\CertificationRevocation;
use App\Http\Resources\Certifications\CertificationSourceEvent;
use App\Http\Resources\Certifications\CertificationSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Requirements\Requirement as RequirementAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\Tools\ToolSummary;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Courses\Course;
use App\Models\Courses\CourseRequiredCertification;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Requirements\Requirement;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Areas\Areas;
use App\Services\Documents\AttachedDocumentAnswers;
use App\Services\Documents\DocumentVersions;
use App\Services\Events\EventRules;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\HoldingUses;
use App\Services\Queues\NamesShown;
use App\Services\Requirements\Requirements;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Courses\CoursesFor;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\PermissionGiving;
use App\Support\PublicId;

/**
 * The answers of the certifications part (docs/design.md CERT-1, CERT-6, CERT-10, SEC-10, R129): a
 * certification with its area and courses, its read with the tools, areas and courses that require it and the courses whose instructors
 * hold it, and a holding with where it stands today, worked out by
 * {@see CertificationStandings}, its last grant and its refresher course with that course's next class. A
 * page of certifications, and the read of one, is read in a fixed number of statements, and a page of holdings in a fixed
 * number and one more for each refresher course its certifications name. Who granted and who revoked are
 * named only to a caller who may see their names, and null to any other; the holder is always named, so a
 * holding of a person whose name the caller may not see is not given at all. A grant by completing a class
 * names the class, by its title, read in one statement more. A holding answers the permissions its
 * certification carries and its last use (PRM-8), read for the page in four statements more. A certification
 * answers the documents it carries that the caller may read, every one to whoever manages it, and a holding those
 * of its certification that the caller may read while it can still be the holder's, read for the page in two
 * statements more and one for each audience among them (CNT-7, CNT-2). The requirements a grant was made past
 * (CERT-4, CERT-15) are given only to the holder and to a caller who may grant the certification, the question
 * the read of a person's requirements asks: it is asked only of a grant made past them, once for each such
 * certification, and to anyone else they are null.
 */
final readonly class CertificationAnswers
{
    /**
     * @param  CertificationHoldings  $holdings  The last grants and where each holding stands.
     * @param  NamesShown  $names  Whose names the caller may see.
     * @param  CertificationRefreshers  $refreshers  Each certification's refresher course and its next class.
     * @param  EventRules  $rules  The title of each class a grant came from.
     * @param  LimitedReach  $limits  Which areas a caller who may see tools or areas only in some reaches.
     * @param  Areas  $areas  The areas inside each.
     * @param  IntegrationKeyService  $keys  The id of a key that granted or revoked a holding.
     * @param  CertificationSources  $sources  The permissions each certification carries.
     * @param  HoldingUses  $uses  When each holding of a certification that carries permissions was last used.
     * @param  AttachedDocumentAnswers  $documents  The documents each certification carries.
     * @param  NeededByRoles  $roles  The roles of each holder that need the certification held.
     * @param  PermissionAnswer  $permissions  Which courses a caller reaches, and whether they read or manage every course.
     * @param  CertificationRequirements  $requirements  What each certification requires.
     * @param  Requirements  $lists  The agreements the requirements name.
     * @param  DocumentVersions  $versions  The version each agreement required stands at.
     * @param  RecordReach  $reach  Whether a caller may grant a certification, asked without counting as a use.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private NamesShown $names,
        private CertificationRefreshers $refreshers,
        private EventRules $rules,
        private LimitedReach $limits,
        private Areas $areas,
        private IntegrationKeyService $keys,
        private CertificationSources $sources,
        private HoldingUses $uses,
        private AttachedDocumentAnswers $documents,
        private NeededByRoles $roles,
        private PermissionAnswer $permissions,
        private CertificationRequirements $requirements,
        private Requirements $lists,
        private DocumentVersions $versions,
        private RecordReach $reach,
    ) {}

    /**
     * The answer for one certification, as its read and every write to it give it: with the tools, the
     * areas and the courses that require it, those the caller may see, and, for the read alone and to a
     * caller who reads or manages every course, the courses whose instructors hold it.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  Caller  $caller  Who is answered.
     * @param  bool  $read  Whether it is the read's answer, which alone names the courses whose instructors hold it.
     */
    public function certification(Certification $certification, Caller $caller, bool $read = false): CertificationAnswer
    {
        (new Certification)->newCollection([$certification])->load(['area', 'course', 'refresherCourse']);
        $everyCourse = $this->readsEveryCourse($caller);

        return $this->answerOf($certification, $this->sources->apartOfEach([$certification->id])[$certification->id] ?? [], $this->documentsOf([$certification], $caller)[$certification->id] ?? [], $this->requirementsOf([$certification->id])[$certification->id] ?? [], $this->requiredBy($certification, $caller, $everyCourse), $read && $everyCourse ? $this->instructorCourses($certification) : null);
    }

    /**
     * The answers for a page of certifications, their areas and courses read at once.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @param  Caller  $caller  Who is answered, who is given the documents they may read.
     * @return list<CertificationAnswer>
     */
    public function certifications(array $certifications, Caller $caller): array
    {
        (new Certification)->newCollection($certifications)->load(['area', 'course', 'refresherCourse']);

        $keys = array_map(static fn (Certification $certification): int => $certification->id, $certifications);
        $apart = $this->sources->apartOfEach($keys);
        $documents = $this->documentsOf($certifications, $caller);
        $requirements = $this->requirementsOf($keys);

        return array_map(fn (Certification $certification): CertificationAnswer => $this->answerOf($certification, $apart[$certification->id] ?? [], $documents[$certification->id] ?? [], $requirements[$certification->id] ?? []), $certifications);
    }

    /**
     * The answers for a batch of the certifications' report, each as the list answers it but for its
     * documents, which are the reader's own and which the report does not show (docs/design.md REP-3):
     * their areas, courses and permissions apart read at once, in the same statements for any number.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @return list<CertificationAnswer>
     */
    public function rows(array $certifications): array
    {
        (new Certification)->newCollection($certifications)->load(['area', 'course', 'refresherCourse']);
        $keys = array_map(static fn (Certification $certification): int => $certification->id, $certifications);
        $apart = $this->sources->apartOfEach($keys);
        $requirements = $this->requirementsOf($keys);

        return array_map(fn (Certification $certification): CertificationAnswer => $this->answerOf($certification, $apart[$certification->id] ?? [], [], $requirements[$certification->id] ?? []), $certifications);
    }

    /**
     * The documents each certification carries that the caller may read, and every one of a certification the
     * caller manages, since they set its list: whoever manages every certification, or a steward of an area for a
     * certification managed from it or from an area inside it, with their powers live. Two statements and one for
     * each audience among them, and one more for a steward's areas, however many certifications.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @param  Caller  $caller  Who is answered.
     * @return array<int, list<DocumentSummary>> By the certification's row key.
     */
    private function documentsOf(array $certifications, Caller $caller): array
    {
        $keys = array_map(static fn (Certification $certification): int => $certification->id, $certifications);
        $managed = $this->within($caller, Permission::CertificationsCertificationEdit);
        $whole = $managed === null ? $keys : array_values(array_map(
            static fn (Certification $certification): int => $certification->id,
            array_filter($certifications, static fn (Certification $certification): bool => $certification->area_id !== null && in_array($certification->area_id, $managed, true)),
        ));

        return $this->documents->ofCertifications($keys, $caller, $whole);
    }

    /**
     * The answer for a certification, with the permissions it carries: none at every level and everywhere
     * where it was read before the migration that lets it carry them.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  list<Permission>  $apart  The permissions apart it carries.
     * @param  list<DocumentSummary>  $documents  The documents it carries, in order.
     * @param  list<RequirementAnswer>  $requirements  What it requires, in order.
     * @param  ?CertificationRequiredBy  $requiredBy  What requires it; null for a row.
     * @param  ?list<CourseSummary>  $instructorCourses  The courses whose instructors hold it; null for a row, and for a caller who does not read every course.
     */
    private function answerOf(Certification $certification, array $apart, array $documents, array $requirements, ?CertificationRequiredBy $requiredBy = null, ?array $instructorCourses = null): CertificationAnswer
    {
        $withLevels = array_key_exists(Certification::levelColumn(PermissionArea::Members), $certification->getAttributes());
        $within = match ($withLevels ? $certification->permissionsWithin() : null) {
            null => GivenWithin::Everywhere,
            PermissionsWithin::Area => GivenWithin::Area,
            PermissionsWithin::Course => GivenWithin::Course,
            false => null,
        };

        return CertificationAnswer::of($certification, $withLevels ? $certification->levels() : AreaLevels::everywhere(Level::None), $apart, $within, $documents, $requirements, $requiredBy, $instructorCourses);
    }

    /**
     * What each certification requires, in its order, each agreement at the version it stands at: three
     * statements however many, the lists, the agreements and their versions. Every agreement is the
     * organization's and every member signs it, so each is named to whoever is given the certification.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<RequirementAnswer>> By the certification's row key; one that requires nothing is left out.
     */
    public function requirementsOf(array $certificationKeys): array
    {
        return array_map(array_values(...), $this->answersOfLists($this->requirements->of($certificationKeys)));
    }

    /**
     * Some lists of requirements already read, each as its holder's answer names it, each agreement at the
     * version it stands at: two statements however many, the agreements and their versions.
     *
     * @param  array<int, list<Requirement>>  $lists  Each list, in its order, by its holder's row key.
     * @return array<int, array<int, RequirementAnswer>> By the holder's row key, then the requirement's, in the list's order.
     */
    public function answersOfLists(array $lists): array
    {
        $agreements = $this->lists->agreementsOf($lists === [] ? [] : array_merge(...array_values($lists)));
        $current = $this->versions->currentOf(array_values($agreements));
        $answers = [];
        foreach ($lists as $holderKey => $requirements) {
            foreach ($requirements as $requirement) {
                $agreement = $requirement->document_id === null ? null : $agreements[$requirement->document_id];
                // A requirement names an agreement, never a link, so there is no address to give.
                $answers[$holderKey][$requirement->id] = new RequirementAnswer($requirement->type, $agreement === null ? null : DocumentSummary::of($agreement, $current[$agreement->id], false), $requirement->accepts);
            }
        }

        return $answers;
    }

    /**
     * The answer for one holding, as it stands today.
     *
     * @param  CertificationHolding  $holding  The holding, saved.
     * @param  Caller  $caller  Who is answered.
     */
    public function holding(CertificationHolding $holding, Caller $caller): HoldingAnswer
    {
        return $this->holdingAnswers([$holding], $caller)[0];
    }

    /**
     * The answers for a page of holdings, as each stands today, with their people, certifications and
     * last grants read at once.
     *
     * @param  list<CertificationHolding>  $holdings  The holdings, saved.
     * @param  Caller  $caller  Who is answered.
     * @return list<HoldingAnswer>
     */
    public function holdingAnswers(array $holdings, Caller $caller): array
    {
        if ($holdings === []) {
            return [];
        }
        (new CertificationHolding)->newCollection($holdings)->load(['person', 'certification']);
        $last = $this->holdings->lastGrants($holdings);
        $people = $this->people([
            ...array_map(static fn (CertificationHolding $holding): ?int => $holding->revoked_by_person_id, $holdings),
            ...array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_person_id, array_values($last)),
        ]);
        $keys = $this->keys->publicIdsOf([
            ...array_map(static fn (CertificationHolding $holding): ?int => $holding->revoked_by_integration_key_id, $holdings),
            ...array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_integration_key_id, array_values($last)),
        ]);
        $keyed = static fn (?int $key): ?PublicId => $key === null ? null : ($keys[$key] ?? null);
        $shown = $this->names->for($caller);
        $named = static fn (?int $key): ?PersonSummary => $key !== null && isset($people[$key]) && $shown($people[$key]) ? PersonSummary::of($people[$key]) : null;
        $today = $this->holdings->today();
        $sources = $this->sources(array_values($last));
        $certifications = [];
        foreach ($holdings as $holding) {
            $certifications[$holding->certification_id] = $holding->certification;
        }
        $refreshers = $this->refreshers->of(array_values($certifications));
        $carries = [];
        foreach ($this->sources->givingsOfEach(array_values($certifications)) as $certificationKey => $givings) {
            $carried = array_map(static fn (PermissionGiving $giving): string => $giving->permission->value, $givings);
            $carries[$certificationKey] = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission->value, $carried, true)));
        }
        $carrying = array_values(array_filter($holdings, static fn (CertificationHolding $holding): bool => ($carries[$holding->certification_id] ?? []) !== []));
        $used = $this->uses->lastUsedAt(HoldingType::CertificationHolding, array_map(static fn (CertificationHolding $holding): int => $holding->id, $carrying));
        // What each certification carries is presented to the caller, those they may read, while a holding of it can still be theirs.
        $documents = $this->documents->ofCertifications(array_keys($certifications), $caller);
        $needing = $this->roles->rolesNeeding(array_map(static fn (CertificationHolding $holding): int => $holding->person_id, $holdings), array_keys($certifications));
        $unmetShown = $this->unmetShown($caller, array_map(static fn (CertificationHolding $holding): array => [$last[$holding->id] ?? throw new \LogicException('A holding has a grant.'), $holding], $holdings));
        $answers = [];
        foreach ($holdings as $holding) {
            $grant = $last[$holding->id] ?? throw new \LogicException('A holding has a grant.');
            $standing = $this->holdings->standingOf($holding, $holding->certification, $grant, $today);
            $answers[] = new HoldingAnswer(
                $holding->publicId(),
                PersonSummary::of($holding->person),
                CertificationSummary::of($holding->certification),
                $standing->state,
                $standing->validFrom,
                $standing->validUntil,
                $standing->renewableFrom,
                $standing->renewableUntil,
                GrantAnswer::of($grant, $named($grant->granted_by_person_id), $keyed($grant->granted_by_integration_key_id), $grant->event_id === null ? null : ($sources[$grant->event_id] ?? null), isset($unmetShown[$grant->id])),
                $refreshers[$holding->certification_id] ?? null,
                $holding->revoked_at === null ? null : new CertificationRevocation($holding->revoked_at, $named($holding->revoked_by_person_id), $keyed($holding->revoked_by_integration_key_id), (string) $holding->revocation_reason),
                array_map(CertificationNeededBy::of(...), $needing[$holding->person_id][$holding->certification_id] ?? []),
                $holding->created_at,
                $holding->updated_at,
                $used[$holding->id] ?? null,
                $carries[$holding->certification_id] ?? [],
                array_map(CarriedPermission::of(...), $carries[$holding->certification_id] ?? []),
                $standing->state->renewable() ? $documents[$holding->certification_id] ?? [] : [],
                $holding->person,
            );
        }

        return $answers;
    }

    /**
     * The answers for a page of grants of one holding, who granted each read at once.
     *
     * @param  list<CertificationGrant>  $grants  The grants.
     * @param  CertificationHolding  $holding  The holding they are under.
     * @param  Caller  $caller  Who is answered.
     * @return list<GrantAnswer>
     */
    public function grants(array $grants, CertificationHolding $holding, Caller $caller): array
    {
        $unmetShown = $this->unmetShown($caller, array_map(static fn (CertificationGrant $grant): array => [$grant, $holding], $grants));
        $people = $this->people(array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_person_id, $grants));
        $keys = $this->keys->publicIdsOf(array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_integration_key_id, $grants));
        $shown = $this->names->for($caller);
        $sources = $this->sources($grants);

        return array_map(static function (CertificationGrant $grant) use ($people, $keys, $shown, $sources, $unmetShown): GrantAnswer {
            $by = $grant->granted_by_person_id === null ? null : $people[$grant->granted_by_person_id] ?? null;

            return GrantAnswer::of($grant, $by !== null && $shown($by) ? PersonSummary::of($by) : null, $grant->granted_by_integration_key_id === null ? null : ($keys[$grant->granted_by_integration_key_id] ?? null), $grant->event_id === null ? null : ($sources[$grant->event_id] ?? null), isset($unmetShown[$grant->id]));
        }, $grants);
    }

    /**
     * The tools and the areas, not retired, that require a certification, each by name, with those the
     * caller may not see left out: a tool or an area outside the areas a limited caller reaches, and a
     * tool in no area for any limited caller, as the lists of tools and areas leave them out.
     *
     * The courses not retired that require it before registering (CERT-5), by name: every one to a
     * caller who reads or manages every course, and to anyone else those of an audience they reach, as the
     * list of courses decides it, with the filter in the query.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  Caller  $caller  Who is answered.
     * @param  bool  $everyCourse  Whether the caller reads or manages every course.
     */
    private function requiredBy(Certification $certification, Caller $caller, bool $everyCourse): CertificationRequiredBy
    {
        $toolsWithin = $this->within($caller, Permission::AccessToolView);
        $areasWithin = $this->within($caller, Permission::AccessAreaView);
        $tools = [];
        if ($toolsWithin !== []) {
            $query = Tool::query()->whereNull('retired_at')->whereIn('id', ToolCertification::query()->where('certification_id', $certification->id)->select('tool_id'));
            if ($toolsWithin !== null) {
                $query->whereIn('area_id', $toolsWithin);
            }
            $tools = array_values($query->orderBy('name')->orderBy('id')->get()->all());
        }
        $areas = [];
        if ($areasWithin !== []) {
            $query = Area::query()->whereNull('retired_at')->whereIn('id', AreaCertification::query()->where('certification_id', $certification->id)->select('area_id'));
            if ($areasWithin !== null) {
                $query->whereIn('id', $areasWithin);
            }
            $areas = array_values($query->orderBy('name')->orderBy('id')->get()->all());
        }

        // A token its person narrowed away from the events area is given no course, as its choice keeps it.
        $audiences = ! TokenChoice::givesAreaOf($caller, Permission::EventsCourseView, Permission::EventsCourseMineView) ? [] : ($everyCourse ? null : $this->audiencesOf($caller));
        $courses = [];
        if ($audiences !== []) {
            $query = Course::query()->whereNull('retired_at')->whereIn('id', CourseRequiredCertification::query()->where('certification_id', $certification->id)->select('course_id'));
            if ($audiences !== null) {
                $query->whereIn('audience', array_map(static fn (EventAudience $audience): string => $audience->value, $audiences));
            }
            $courses = array_values($query->orderBy('name')->orderBy('id')->get()->all());
        }

        return new CertificationRequiredBy(
            array_map(ToolSummary::of(...), $tools),
            array_map(static fn (Area $area): AreaSummary => new AreaSummary($area->publicId(), $area->name), $areas),
            array_map(static fn (Course $course): CourseSummary => new CourseSummary($course->publicId(), $course->name), $courses),
        );
    }

    /**
     * The courses not retired whose instructor certification it is (CERT-11), by name.
     *
     * @param  Certification  $certification  The certification, saved.
     * @return list<CourseSummary>
     */
    private function instructorCourses(Certification $certification): array
    {
        $courses = Course::query()->whereNull('retired_at')->where('instructor_certification_id', $certification->id)->orderBy('name')->orderBy('id')->get()->all();

        return array_values(array_map(static fn (Course $course): CourseSummary => new CourseSummary($course->publicId(), $course->name), $courses));
    }

    /**
     * Whether the caller holds the permission to read or to manage every course, as a course asks it
     * before it gives its own instructor certification; never for a token its person narrowed away from
     * the events area.
     *
     * @param  Caller  $caller  Who is answered.
     */
    private function readsEveryCourse(Caller $caller): bool
    {
        if (! TokenChoice::givesAreaOf($caller, Permission::EventsCourseView, Permission::EventsCourseMineView)) {
            return false;
        }

        return $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) === true
            || $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseEdit) === true;
    }

    /**
     * The audiences whose courses a caller who does not read every course reaches: those the permission
     * function answers the caller is in, asked once for each audience, as the list of courses asks it.
     *
     * @param  Caller  $caller  Who is answered.
     * @return list<EventAudience>
     */
    private function audiencesOf(Caller $caller): array
    {
        return array_values(array_filter(EventAudience::cases(), fn (EventAudience $audience): bool => $this->permissions->forRecord($caller, [Permission::EventsCourseView, Permission::EventsCourseMineView], new CoursesFor($audience)) === true));
    }

    /**
     * The areas, by row key, in which a caller may see the records a permission is for: null where they
     * may see them everywhere, and empty where nowhere.
     *
     * @param  Caller  $caller  Who is answered.
     * @param  Permission  $permission  The permission to see them, one a holding may be limited to an area for.
     * @return ?list<int>
     */
    private function within(Caller $caller, Permission $permission): ?array
    {
        $limited = $this->limits->limitedTo($caller, $permission, HoldingLimitType::Area);

        return $limited === null ? null : $this->areas->keysWithin($limited);
    }

    /**
     * Of some grants, those whose requirements granted past the caller is given (CERT-4, CERT-15): the holder's
     * own, and those of a certification the caller may grant, as the read of a person's requirements asks it,
     * without counting as a use. Only a grant made past them is asked about, and each certification once.
     *
     * @param  Caller  $caller  Who is answered.
     * @param  list<array{0: CertificationGrant, 1: CertificationHolding}>  $grants  Each grant, with the holding it is under.
     * @return array<int, true> By the grant's row key, those given.
     */
    private function unmetShown(Caller $caller, array $grants): array
    {
        $self = $caller->signedInPersonId();
        $mayGrant = [];
        $shown = [];
        foreach ($grants as [$grant, $holding]) {
            if ($grant->unmet_requirements === null) {
                continue;
            }
            if ($self !== null && $self->value === $holding->person->public_id) {
                $shown[$grant->id] = true;

                continue;
            }
            $mayGrant[$holding->certification_id] ??= $this->reach->forRecordUnstamped($caller, Permission::CertificationsCertificationHoldingCreate, $holding->certification) === true;
            if ($mayGrant[$holding->certification_id]) {
                $shown[$grant->id] = true;
            }
        }

        return $shown;
    }

    /**
     * The classes some grants came from, each by its title.
     *
     * @param  list<CertificationGrant>  $grants  The grants.
     * @return array<int, CertificationSourceEvent> By the classes' row keys.
     */
    private function sources(array $grants): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (CertificationGrant $grant): ?int => $grant->event_id, $grants), static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        /** @var list<Event> $events */
        $events = array_values(Event::query()->whereKey($keys)->get()->all());
        $rules = $this->rules->of($events);
        $sources = [];
        foreach ($events as $event) {
            $sources[$event->id] = new CertificationSourceEvent($event->publicId(), $rules[$event->id]->title);
        }

        return $sources;
    }

    /**
     * Some people by their row keys, in one statement.
     *
     * @param  list<?int>  $keys  The row keys; null for none.
     * @return array<int, Person>
     */
    private function people(array $keys): array
    {
        $wanted = array_values(array_unique(array_filter($keys, static fn (?int $key): bool => $key !== null)));
        $found = [];
        foreach ($wanted === [] ? [] : Person::query()->whereKey($wanted)->get() as $person) {
            $found[$person->id] = $person;
        }

        return $found;
    }
}
