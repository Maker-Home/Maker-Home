<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\LimitedAuthorization;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Permissions\RoleRequirements;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Permissions\GrantedWithin;
use App\Enums\Permissions\GrantType;
use App\Enums\Sessions\ProgramAudience;
use App\Http\Resources\Certifications\CarriedPermission;
use App\Http\Resources\Certifications\Certification as CertificationResource;
use App\Http\Resources\Certifications\CertificationGrant as GrantResource;
use App\Http\Resources\Certifications\CertificationHolding as HoldingResource;
use App\Http\Resources\Certifications\CertificationNeededBy;
use App\Http\Resources\Certifications\CertificationRequiredBy;
use App\Http\Resources\Certifications\CertificationRevocation;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Reference;
use App\Http\Resources\Requirements\Requirement as RequirementResource;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramRequiredCertification;
use App\Models\Requirements\Requirement;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Areas\Areas;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\Documents\DocumentVersions;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\GrantUses;
use App\Services\Permissions\PersonMentions;
use App\Services\Requirements\Requirements;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Permissions\PermissionGrant;
use App\Support\Programs\ProgramsFor;

/**
 * The answers of the certifications part (docs/design.md CERT-1, CERT-6, CERT-10, SEC-10, R129): a
 * certification with its area and programs, its read with the tools, areas and programs that require it and the programs whose instructors
 * hold it, and a holding with where it stands today, worked out by
 * {@see CertificationStatuses}, its last grant and its refresher program with that program's next class. A
 * page of certifications, and the read of one, is read in a fixed number of statements, and a page of holdings in a fixed
 * number and one more for each refresher program its certifications name. Who granted and who revoked are
 * named only to a caller signed in or an integration key, and null to any other, and so is the holder. A grant by completing a class
 * names the class, by its title, read in one statement more. A holding answers the permissions its
 * certification carries and its last use (PRM-8), read for the page in four statements more. A certification
 * answers the documents it carries that the caller may read, every one to whoever manages it, and a holding those
 * of its certification that the caller may read while it can still be the holder's, read for the page in two
 * statements more and one for each audience among them (CNT-7, CNT-2). The requirements a grant was made past
 * (CERT-4, CERT-15) are given only to the holder and to a caller who may grant the certification, the question
 * the read of a person's requirements asks: it is asked only of a grant made past them, once for each such
 * certification, and to anyone else they are null.
 */
final readonly class CertificationResources
{
    /**
     * @param  CertificationHoldings  $holdings  The last grants and where each holding stands.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  CertificationRefreshers  $refreshers  Each certification's refresher program and its next session.
     * @param  SessionRules  $rules  The title of each class a grant came from.
     * @param  LimitedAuthorization  $limits  Which areas a caller who may see tools or areas only in some reaches.
     * @param  Areas  $areas  The areas inside each.
     * @param  IntegrationKeyService  $keys  The id of a key that granted or revoked a holding.
     * @param  CertificationSources  $sources  The permissions each certification carries.
     * @param  GrantUses  $uses  When each holding of a certification that carries permissions was last used.
     * @param  AttachedDocumentResources  $documents  The documents each certification carries.
     * @param  RoleRequirements  $roles  The roles of each holder that need the certification held.
     * @param  Authorizer  $permissions  Which programs a caller reaches, and whether they read or manage every program.
     * @param  CertificationRequirements  $requirements  What each certification requires.
     * @param  Requirements  $lists  The agreements the requirements name.
     * @param  DocumentVersions  $versions  The version each agreement required stands at.
     * @param  RecordAuthorization  $authorization  Whether a caller may grant a certification, asked without counting as a use.
     */
    public function __construct(
        private CertificationHoldings $holdings,
        private PersonMentions $mentions,
        private CertificationRefreshers $refreshers,
        private SessionRules $rules,
        private LimitedAuthorization $limits,
        private Areas $areas,
        private IntegrationKeyService $keys,
        private CertificationSources $sources,
        private GrantUses $uses,
        private AttachedDocumentResources $documents,
        private RoleRequirements $roles,
        private Authorizer $permissions,
        private CertificationRequirements $requirements,
        private Requirements $lists,
        private DocumentVersions $versions,
        private RecordAuthorization $authorization,
    ) {}

    /**
     * The answer for one certification, as its read and every write to it give it: with the tools, the
     * areas and the programs that require it, those the caller may see, and, for the read alone and to a
     * caller who reads or manages every program, the programs whose instructors hold it.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  Caller  $caller  Who is answered.
     * @param  bool  $read  Whether it is the read's answer, which alone names the programs whose instructors hold it.
     */
    public function certification(Certification $certification, Caller $caller, bool $read = false): CertificationResource
    {
        (new Certification)->newCollection([$certification])->load(['area', 'program', 'refresherProgram']);
        $everyProgram = $this->readsEveryProgram($caller);

        return $this->getResource($certification, $this->sources->heldOfEach([$certification->id])[$certification->id] ?? [], $this->documentsOf([$certification], $caller)[$certification->id] ?? [], $this->requirementsOf([$certification->id])[$certification->id] ?? [], $this->requiredBy($certification, $caller, $everyProgram), $read && $everyProgram ? $this->instructorPrograms($certification) : null);
    }

    /**
     * The answers for a page of certifications, their areas and programs read at once.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @param  Caller  $caller  Who is answered, who is given the documents they may read.
     * @return list<CertificationResource>
     */
    public function certifications(array $certifications, Caller $caller): array
    {
        (new Certification)->newCollection($certifications)->load(['area', 'program', 'refresherProgram']);

        $keys = array_map(static fn (Certification $certification): int => $certification->id, $certifications);
        $held = $this->sources->heldOfEach($keys);
        $documents = $this->documentsOf($certifications, $caller);
        $requirements = $this->requirementsOf($keys);

        return array_map(fn (Certification $certification): CertificationResource => $this->getResource($certification, $held[$certification->id] ?? [], $documents[$certification->id] ?? [], $requirements[$certification->id] ?? []), $certifications);
    }

    /**
     * The answers for a batch of the certifications' report, each as the list answers it but for its
     * documents, which are the reader's own and which the report does not show (docs/design.md REP-3):
     * their areas, programs and permissions read at once, in the same statements for any number.
     *
     * @param  list<Certification>  $certifications  The certifications, saved.
     * @return list<CertificationResource>
     */
    public function rows(array $certifications): array
    {
        (new Certification)->newCollection($certifications)->load(['area', 'program', 'refresherProgram']);
        $keys = array_map(static fn (Certification $certification): int => $certification->id, $certifications);
        $held = $this->sources->heldOfEach($keys);
        $requirements = $this->requirementsOf($keys);

        return array_map(fn (Certification $certification): CertificationResource => $this->getResource($certification, $held[$certification->id] ?? [], [], $requirements[$certification->id] ?? []), $certifications);
    }

    /**
     * The documents each certification carries that the caller may read, and every one of a certification the
     * caller manages, since they set its list: whoever manages every certification, or a steward of an area for a
     * certification that belongs to it or to an area inside it, with their powers live. Two statements and one for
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
     * The answer for a certification, with the permissions it holds: none, and everywhere, where it was read
     * without the column of their reach.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  list<Permission>  $held  The permissions it holds.
     * @param  list<DocumentSummary>  $documents  The documents it carries, in order.
     * @param  list<RequirementResource>  $requirements  What it requires, in order.
     * @param  ?CertificationRequiredBy  $requiredBy  What requires it; null for a row.
     * @param  ?list<Reference>  $instructorPrograms  The programs whose instructors hold it; null for a row, and for a caller who does not read every program.
     */
    private function getResource(Certification $certification, array $held, array $documents, array $requirements, ?CertificationRequiredBy $requiredBy = null, ?array $instructorPrograms = null): CertificationResource
    {
        $withReach = array_key_exists('permissions_within', $certification->getAttributes());
        $within = match ($withReach ? $certification->permissionsWithin() : null) {
            null => GrantedWithin::Everywhere,
            PermissionsWithin::Area => GrantedWithin::Area,
            PermissionsWithin::Program => GrantedWithin::Program,
            false => null,
        };

        return CertificationResource::of($certification, $held, $within, $documents, $requirements, $requiredBy, $instructorPrograms);
    }

    /**
     * What each certification requires, in its order, each agreement at the version it stands at: three
     * statements however many, the lists, the agreements and their versions. Every agreement is the
     * organization's and every member signs it, so each is named to whoever is given the certification.
     *
     * @param  list<int>  $certificationKeys  The certifications' row keys.
     * @return array<int, list<RequirementResource>> By the certification's row key; one that requires nothing is left out.
     */
    public function requirementsOf(array $certificationKeys): array
    {
        return array_map(array_values(...), $this->getResourcesByList($this->requirements->of($certificationKeys)));
    }

    /**
     * Some lists of requirements already read, each as its holder's answer names it, each agreement at the
     * version it stands at: two statements however many, the agreements and their versions.
     *
     * @param  array<int, list<Requirement>>  $lists  Each list, in its order, by its holder's row key.
     * @return array<int, array<int, RequirementResource>> By the holder's row key, then the requirement's, in the list's order.
     */
    public function getResourcesByList(array $lists): array
    {
        $agreements = $this->lists->agreementsOf($lists === [] ? [] : array_merge(...array_values($lists)));
        $current = $this->versions->currentOf(array_values($agreements));
        $resources = [];
        foreach ($lists as $holderKey => $requirements) {
            foreach ($requirements as $requirement) {
                $agreement = $requirement->document_id === null ? null : $agreements[$requirement->document_id];
                // A requirement names an agreement, never a link, so there is no address to give.
                $resources[$holderKey][$requirement->id] = new RequirementResource($requirement->type, $agreement === null ? null : DocumentSummary::of($agreement, $current[$agreement->id], false), $requirement->accepts);
            }
        }

        return $resources;
    }

    /**
     * The answer for one holding, as it stands today.
     *
     * @param  CertificationHolding  $holding  The holding, saved.
     * @param  Caller  $caller  Who is answered.
     */
    public function holding(CertificationHolding $holding, Caller $caller): HoldingResource
    {
        return $this->getHoldingResources([$holding], $caller)[0];
    }

    /**
     * The answers for a page of holdings, as each stands today, with their people, certifications and
     * last grants read at once.
     *
     * @param  list<CertificationHolding>  $holdings  The holdings, saved.
     * @param  Caller  $caller  Who is answered.
     * @return list<HoldingResource>
     */
    public function getHoldingResources(array $holdings, Caller $caller): array
    {
        if ($holdings === []) {
            return [];
        }
        (new CertificationHolding)->newCollection($holdings)->load(['person', 'certification.area']);
        $last = $this->holdings->lastGrants($holdings);
        $people = $this->people([
            ...array_map(static fn (CertificationHolding $holding): ?int => $holding->revoked_by_person_id, $holdings),
            ...array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_person_id, array_values($last)),
        ]);
        $keys = $this->keys->referencesOf([
            ...array_map(static fn (CertificationHolding $holding): ?int => $holding->revoked_by_integration_key_id, $holdings),
            ...array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_integration_key_id, array_values($last)),
        ]);
        $keyed = static fn (?int $key): ?Reference => $key === null ? null : ($keys[$key] ?? null);
        $shown = $this->mentions->givenTo($caller);
        $named = static fn (?int $key): ?Reference => $key !== null && isset($people[$key]) && $shown($people[$key]) ? Reference::of($people[$key]) : null;
        $today = $this->holdings->today();
        $sources = $this->sources(array_values($last));
        $certifications = [];
        foreach ($holdings as $holding) {
            $certifications[$holding->certification_id] = $holding->certification;
        }
        $refreshers = $this->refreshers->of(array_values($certifications));
        $carries = [];
        foreach ($this->sources->listGrantsByCertification(array_values($certifications)) as $certificationKey => $permissionGrants) {
            $carried = array_map(static fn (PermissionGrant $permissionGrant): string => $permissionGrant->permission->value, $permissionGrants);
            $carries[$certificationKey] = array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission->value, $carried, true)));
        }
        $carrying = array_values(array_filter($holdings, static fn (CertificationHolding $holding): bool => ($carries[$holding->certification_id] ?? []) !== []));
        $used = $this->uses->lastUsedAt(GrantType::CertificationHolding, array_map(static fn (CertificationHolding $holding): int => $holding->id, $carrying));
        // What each certification carries is presented to the caller, those they may read, while a holding of it can still be theirs.
        $documents = $this->documents->ofCertifications(array_keys($certifications), $caller);
        $needing = $this->roles->listRolesRequiring(array_map(static fn (CertificationHolding $holding): int => $holding->person_id, $holdings), array_keys($certifications));
        $unmetShown = $this->unmetShown($caller, array_map(static fn (CertificationHolding $holding): array => [$last[$holding->id] ?? throw new \LogicException('A holding has a grant.'), $holding], $holdings));
        $resources = [];
        foreach ($holdings as $holding) {
            $grant = $last[$holding->id] ?? throw new \LogicException('A holding has a grant.');
            $status = $this->holdings->getStatus($holding, $holding->certification, $grant, $today);
            $resources[] = new HoldingResource(
                $holding->publicId(),
                Reference::of($holding->person),
                Reference::of($holding->certification),
                $status->state,
                $status->validFrom,
                $status->validUntil,
                $status->renewableFrom,
                $status->renewableUntil,
                GrantResource::of($grant, $named($grant->granted_by_person_id), $keyed($grant->granted_by_integration_key_id), $grant->session_id === null ? null : ($sources[$grant->session_id] ?? null), isset($unmetShown[$grant->id])),
                $refreshers[$holding->certification_id] ?? null,
                $holding->revoked_at === null ? null : new CertificationRevocation($holding->revoked_at, $named($holding->revoked_by_person_id), $keyed($holding->revoked_by_integration_key_id), (string) $holding->revocation_reason),
                array_map(CertificationNeededBy::of(...), $needing[$holding->person_id][$holding->certification_id] ?? []),
                $holding->created_at,
                $holding->updated_at,
                $used[$holding->id] ?? null,
                $carries[$holding->certification_id] ?? [],
                array_map(CarriedPermission::of(...), $carries[$holding->certification_id] ?? []),
                $status->state->renewable() ? $documents[$holding->certification_id] ?? [] : [],
                Reference::ofAny($holding->certification->area_id === null ? null : $holding->certification->area),
                $holding->person,
            );
        }

        return $resources;
    }

    /**
     * The answers for a page of grants of one holding, who granted each read at once.
     *
     * @param  list<CertificationGrant>  $grants  The grants.
     * @param  CertificationHolding  $holding  The holding they are under.
     * @param  Caller  $caller  Who is answered.
     * @return list<GrantResource>
     */
    public function grants(array $grants, CertificationHolding $holding, Caller $caller): array
    {
        $unmetShown = $this->unmetShown($caller, array_map(static fn (CertificationGrant $grant): array => [$grant, $holding], $grants));
        $people = $this->people(array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_person_id, $grants));
        $keys = $this->keys->referencesOf(array_map(static fn (CertificationGrant $grant): ?int => $grant->granted_by_integration_key_id, $grants));
        $shown = $this->mentions->givenTo($caller);
        $sources = $this->sources($grants);

        return array_map(static function (CertificationGrant $grant) use ($people, $keys, $shown, $sources, $unmetShown): GrantResource {
            $by = $grant->granted_by_person_id === null ? null : $people[$grant->granted_by_person_id] ?? null;

            return GrantResource::of($grant, $by !== null && $shown($by) ? Reference::of($by) : null, $grant->granted_by_integration_key_id === null ? null : ($keys[$grant->granted_by_integration_key_id] ?? null), $grant->session_id === null ? null : ($sources[$grant->session_id] ?? null), isset($unmetShown[$grant->id]));
        }, $grants);
    }

    /**
     * The tools and the areas, not retired, that require a certification, each by name, with those the
     * caller may not see left out: a tool or an area outside the areas a limited caller reaches, and a
     * tool in no area for any limited caller, as the lists of tools and areas leave them out.
     *
     * The programs not retired that require it before registering (CERT-5), by name: every one to a
     * caller who reads or manages every program, and to anyone else those of an audience they reach, as the
     * list of programs decides it, with the filter in the query.
     *
     * @param  Certification  $certification  The certification, saved.
     * @param  Caller  $caller  Who is answered.
     * @param  bool  $everyProgram  Whether the caller reads or manages every program.
     */
    private function requiredBy(Certification $certification, Caller $caller, bool $everyProgram): CertificationRequiredBy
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

        // A token its person narrowed away from the events area is given no program, as its choice keeps it.
        $audiences = ! TokenChoice::isGrantedInAreaOf($caller, Permission::EventsProgramView) ? [] : ($everyProgram ? null : $this->audiencesOf($caller));
        $programs = [];
        if ($audiences !== []) {
            $query = Program::query()->whereNull('retired_at')->whereIn('id', ProgramRequiredCertification::query()->where('certification_id', $certification->id)->select('program_id'));
            if ($audiences !== null) {
                $query->whereIn('audience', array_map(static fn (ProgramAudience $audience): string => $audience->value, $audiences));
            }
            $programs = array_values($query->orderBy('name')->orderBy('id')->get()->all());
        }

        return new CertificationRequiredBy(
            array_map(Reference::of(...), $tools),
            array_map(static fn (Area $area): Reference => Reference::of($area), $areas),
            array_map(static fn (Program $program): Reference => Reference::of($program), $programs),
        );
    }

    /**
     * The programs not retired whose instructor certification it is (CERT-11), by name.
     *
     * @param  Certification  $certification  The certification, saved.
     * @return list<Reference>
     */
    private function instructorPrograms(Certification $certification): array
    {
        $programs = Program::query()->whereNull('retired_at')->where('instructor_certification_id', $certification->id)->orderBy('name')->orderBy('id')->get()->all();

        return array_values(array_map(static fn (Program $program): Reference => Reference::of($program), $programs));
    }

    /**
     * Whether the caller holds the permission to read or to manage every program, as a program asks it
     * before it gives its own instructor certification; never for a token its person narrowed away from
     * the events area.
     *
     * @param  Caller  $caller  Who is answered.
     */
    private function readsEveryProgram(Caller $caller): bool
    {
        if (! TokenChoice::isGrantedInAreaOf($caller, Permission::EventsProgramView)) {
            return false;
        }

        return $this->permissions->checkAllRecords($caller, Permission::EventsProgramView) === true
            || $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) === true;
    }

    /**
     * The audiences whose programs a caller who does not read every program reaches: those the permission
     * function answers the caller is in, asked once for each audience, as the list of programs asks it.
     *
     * @param  Caller  $caller  Who is answered.
     * @return list<ProgramAudience>
     */
    private function audiencesOf(Caller $caller): array
    {
        return array_values(array_filter(ProgramAudience::cases(), fn (ProgramAudience $audience): bool => $this->permissions->checkRecord($caller, [Permission::EventsProgramView, Permission::EventsProgramMineView], new ProgramsFor($audience)) === true));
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
        $limited = $this->limits->listLimitedRecordIds($caller, $permission, HoldingLimitType::Area);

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
            $mayGrant[$holding->certification_id] ??= $this->authorization->checkRecordUnstamped($caller, Permission::CertificationsCertificationHoldingCreate, $holding->certification) === true;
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
     * @return array<int, Reference> By the classes' row keys.
     */
    private function sources(array $grants): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (CertificationGrant $grant): ?int => $grant->session_id, $grants), static fn (?int $key): bool => $key !== null)));
        if ($keys === []) {
            return [];
        }
        /** @var list<Session> $sessions */
        $sessions = array_values(Session::query()->whereKey($keys)->get()->all());
        $rules = $this->rules->of($sessions);
        $sources = [];
        foreach ($sessions as $session) {
            $sources[$session->id] = Reference::byId($session->publicId(), $rules[$session->id]->title);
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
