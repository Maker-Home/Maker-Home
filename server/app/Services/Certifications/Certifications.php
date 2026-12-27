<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\GrantsCache;
use App\Contracts\Permissions\RoleRequirements;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationDocument;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramRequiredCertification;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Documents\AttachedDocuments;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleService;
use App\Services\Programs\ProgramCertifications;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationChange;
use App\Support\Certifications\CertificationDetails;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The certifications as admins define them (CERT-1, CERT-6, CERT-7, CERT-12): the one place a certification
 * is made, changed and deleted, found and listed.
 *
 * Who may do so is the permission function's; each change is audited. A change of the validity period takes
 * effect the day it is made, so no holder's period counts its days from before that day. A deleted
 * certification is kept, since its holdings name it: it is still read and listed, takes no change and is
 * granted to nobody. Each change takes the certification's row for update, so two changes of one take turns,
 * and writes nothing where nothing changes. A certification is made holding no permission, and everywhere,
 * once the migration that lets it carry them has run ({@see PermissionsColumns}); what it carries is set by
 * {@see CertificationPermissions} alone, and its requirements are written by {@see CertificationRequirements}
 * under its row's lock. Of a certification that carries permissions, or that a role in use needs, only a
 * holder of the global admin permission changes how long it lasts or how it is earned (PRM-7, CERT-1): such a
 * change takes the lock every change of a role or a holding takes before the certification's row, so it and a
 * set of its permissions take turns, counts only a value that differs from the stored one, and is announced
 * as `certification.permissionsChanged`. Every change and deletion forgets what callers' holdings gave.
 */
final readonly class Certifications
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  MembershipDays  $days  The organization's today, the day a change of the validity period takes effect.
     * @param  PermissionsColumns  $permissionsColumns  Whether a certification keeps what it carries yet.
     * @param  CertificationPermissions  $permissions  Whether one carries permissions, and the guard of a change of one that does.
     * @param  RoleService  $roles  The lock a change of one that carries permissions takes, and whether its caller holds the global admin permission.
     * @param  GrantsCache  $cache  Forgets what callers' holdings gave, after a change.
     * @param  AttachedDocuments  $documents  Writes the documents one carries.
     * @param  RoleRequirements  $neededBy  The role in use that needs one, which keeps it from deletion and its change to a system admin.
     * @param  CertificationRequirements  $requirements  Writes what a person must have before one is granted to them.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MembershipDays $days,
        private PermissionsColumns $permissionsColumns,
        private CertificationPermissions $permissions,
        private RoleService $roles,
        private GrantsCache $cache,
        private AttachedDocuments $documents,
        private RoleRequirements $neededBy,
        private CertificationRequirements $requirements,
    ) {}

    /**
     * Define a certification for a caller, in one transaction with the check that its programs have room for it.
     * The caller has its actor set.
     *
     * @param  CertificationDetails  $details  What it is.
     * @return Certification|Refusal What {@see checkRoomOnPrograms()} refuses, and nothing is made.
     */
    public function createChecked(CertificationDetails $details): Certification|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($details): Certification|Refusal {
            $room = $this->checkRoomOnPrograms($details->program, $details->refresherProgram);

            return $room instanceof Refusal ? $room : $this->create($details);
        });
    }

    /**
     * Define a certification. The caller has its actor set.
     *
     * @param  CertificationDetails  $details  What it is.
     */
    public function create(CertificationDetails $details): Certification
    {
        $withPermissions = $this->permissionsColumns->areThere();

        return $this->connections->connection()->transaction(function () use ($details, $withPermissions): Certification {
            $certification = new Certification([
                'name' => $details->name,
                'description' => $details->description,
                'area_id' => $details->area?->id,
                'validity_days' => $details->validityDays,
                'validity_applies_from' => null,
                'renewal_opens_days' => $details->renewalOpensDays,
                'renewable_days_after_expiry' => $details->renewableDaysAfterExpiry,
                'renews_by_refresher_program' => in_array(RenewalMethod::RefresherProgram, $details->renewalMethods, true),
                'renews_by_program' => in_array(RenewalMethod::Program, $details->renewalMethods, true),
                'renews_by_grant' => in_array(RenewalMethod::Grant, $details->renewalMethods, true),
                'program_id' => $details->program?->id,
                'refresher_program_id' => $details->refresherProgram?->id,
                'retired_at' => null,
            ]);
            if ($withPermissions) {
                // It holds nothing until a system admin gives it permissions.
                $certification->permissions_within = null;
            }
            $certification->save();
            if ($details->requirements !== []) {
                $this->requirements->set($certification, $details->requirements);
            }

            return $certification;
        });
    }

    /**
     * Change a certification. A validity period sent that differs from the one it has takes effect today.
     * The caller has its actor set.
     *
     * @param  Certification  $certification  The certification the path named.
     * @param  CertificationChange  $change  What changes.
     * @param  ?ActedBy  $by  Who changes it; null for the system, as the command line and the samples change it.
     * @return Certification|Refusal The certification as it now stands, or a refusal with code `notFound`
     *                               for one deleted, `permissionMissing` naming `system.globalAdmin` for a
     *                               change of how long one that carries permissions, or that a role in use
     *                               needs (PRM-7), lasts or how it is earned, by a caller who does not hold it, `limitNotAllowed` for no area
     *                               on one whose permissions reach its area, `invalidArgument` naming `programId` for a program that
     *                               requires it before registering, which never also grants it (CERT-5), or
     *                               `certificationInUse` naming `programId` or `refresherProgramId` for any
     *                               program, while a program names it for its teachers (CERT-11), or
     *                               `unknownReference` naming `documentIds` for a document retired since it was
     *                               checked, or what {@see checkRoomOnPrograms()} refuses. The documents it carries, where sent, replace its whole (CNT-7), and so do
     *                               its requirements (CERT-15).
     */
    public function change(Certification $certification, CertificationChange $change, ?ActedBy $by = null): Certification|Refusal
    {
        $today = $this->days->today();
        $sendsGuarded = self::sendsGuarded($change) && $this->permissionsColumns->areThere();

        return $this->connections->connection()->transaction(function () use ($certification, $change, $today, $sendsGuarded, $by): Certification|Refusal {
            if ($sendsGuarded) {
                $this->roles->lock();
            }
            $locked = $this->locked($certification->id);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $changesGuarded = $sendsGuarded && self::changesGuarded($locked, $change);
            $carries = $changesGuarded && $this->permissions->carries($locked);
            $neededBy = ! $carries && $changesGuarded && $this->neededBy->getRoleRequiring($locked->id) !== null;
            $guarded = $carries || $neededBy;
            if ($guarded && $this->roles->refusalOfActing($by ?? ActedBy::system()) !== null) {
                return $carries ? CertificationPermissions::onlyASystemAdmin($locked) : CertificationPermissions::onlyASystemAdminForARole($locked);
            }
            if ($carries && $change->changesArea && $change->area === null && $locked->permissionsWithin() === PermissionsWithin::Area) {
                return CertificationPermissions::noAreaToReach();
            }
            foreach (['name' => $change->name, 'description' => $change->description, 'renewal_opens_days' => $change->renewalOpensDays, 'renewable_days_after_expiry' => $change->renewableDaysAfterExpiry] as $column => $value) {
                if ($value !== null) {
                    $locked->setAttribute($column, $value);
                }
            }
            if ($change->changesArea) {
                $locked->area_id = $change->area?->id;
            }
            if ($change->changesProgram && $change->program !== null && ProgramRequiredCertification::query()->where('program_id', $change->program->id)->where('certification_id', $locked->id)->exists()) {
                return StandardRefusals::invalidArgument(['programId' => 'That program requires this certification, so it cannot also grant it.'], 'programId names a program that requires this certification before registering.');
            }
            $teachers = $this->teachersProgramOf($locked->id);
            foreach (['programId' => $change->changesProgram ? $change->program : null, 'refresherProgramId' => $change->changesRefresherProgram ? $change->refresherProgram : null] as $field => $named) {
                if ($teachers !== null && $named !== null) {
                    return self::forTeachers($field);
                }
            }
            $room = $this->checkRoomOnPrograms($change->changesProgram ? $change->program : null, $change->changesRefresherProgram ? $change->refresherProgram : null, $locked->id);
            if ($room instanceof Refusal) {
                return $room;
            }
            if ($change->changesProgram) {
                $locked->program_id = $change->program?->id;
            }
            if ($change->changesRefresherProgram) {
                $locked->refresher_program_id = $change->refresherProgram?->id;
            }
            if ($change->renewalMethods !== null) {
                $locked->renews_by_refresher_program = in_array(RenewalMethod::RefresherProgram, $change->renewalMethods, true);
                $locked->renews_by_program = in_array(RenewalMethod::Program, $change->renewalMethods, true);
                $locked->renews_by_grant = in_array(RenewalMethod::Grant, $change->renewalMethods, true);
            }
            if ($change->changesValidity && $change->validityDays !== $locked->validity_days) {
                $locked->validity_days = $change->validityDays;
                $locked->validity_applies_from = $today;
            }
            if ($locked->isDirty()) {
                $locked->save();
            }
            $carried = $change->documents === null ? null : $this->documents->setOnCertification($locked, $change->documents);
            if ($carried !== null) {
                return $carried;
            }
            if ($change->requirements !== null) {
                $this->requirements->set($locked, $change->requirements);
            }
            if ($carries) {
                $this->permissions->announce($locked, $by ?? ActedBy::system());
            }
            $this->cache->forget();

            return $locked;
        });
    }

    /**
     * Delete a certification now: it is kept, and granted to nobody. One deleted already is left as it is.
     * One a tool or an area that is not retired still requires is refused, as the decider counts it, and so
     * is one a program not retired requires before registering: setting what they require takes the
     * certification for update too, so the two take turns (CERT-2, CERT-5). One a program only grants or
     * refreshes is deleted and keeps its programs. One a program names for its teachers, retired or not,
     * is refused, since the program's instructors are its holders (CERT-11). One an item's offered row of
     * included units names is refused too, since its holders are given units by it (SVC-11), and so is one
     * a role in use needs, since the role's holders would stop (PRM-7): setting what a role needs holds the
     * certification for share, so the two take turns. The caller has
     * its actor set.
     *
     * @param  Certification  $certification  The certification the path named.
     * @return Certification|Refusal The certification as it now stands, or a refusal with code
     *                               `certificationInUse` while a tool, an area or a program requires it, an
     *                               item includes units with it, a program names it for its teachers, or a
     *                               role in use needs it (PRM-7).
     */
    public function delete(Certification $certification): Certification|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($certification): Certification|Refusal {
            $locked = $this->locked($certification->id) ?? throw new \LogicException('A certification is never removed.');
            if ($locked->retired_at === null && (ToolCertification::query()->where('certification_id', $locked->id)->whereIn('tool_id', Tool::query()->whereNull('retired_at')->select('id'))->exists() || AreaCertification::query()->where('certification_id', $locked->id)->whereIn('area_id', Area::query()->whereNull('retired_at')->select('id'))->exists())) {
                return new Refusal(
                    RefusalCode::CertificationInUse,
                    'A tool or an area still requires this certification. Remove it from what they require first.',
                    'A tool or an area still requires the certification.',
                );
            }
            if ($locked->retired_at === null && ProgramRequiredCertification::query()->where('certification_id', $locked->id)->whereIn('program_id', Program::query()->whereNull('retired_at')->select('id'))->exists()) {
                return new Refusal(
                    RefusalCode::CertificationInUse,
                    'A program still requires this certification before registering. Remove it from what the program requires first.',
                    'A program still requires the certification before registering.',
                );
            }
            if ($locked->retired_at === null && $this->includedWithItems($locked->id)) {
                return new Refusal(
                    RefusalCode::CertificationInUse,
                    'An item still includes units with this certification. Take it off the item\'s included units first.',
                    'An item\'s included units still name the certification.',
                );
            }
            if ($locked->retired_at === null && $this->teachersProgramOf($locked->id) !== null) {
                return self::forTeachers();
            }
            $role = $locked->retired_at === null ? $this->neededBy->getRoleRequiring($locked->id) : null;
            if ($role !== null) {
                return new Refusal(
                    RefusalCode::CertificationInUse,
                    "{$locked->name} is needed by the role {$role->name}. Remove it there first.",
                    'A role in use needs the certification.',
                );
            }
            if ($locked->retired_at === null) {
                $locked->retired_at = CarbonImmutable::instance($this->days->now())->utc();
                $locked->save();
                $this->cache->forget();
            }

            return $locked;
        });
    }

    /**
     * Set which certifications a program grants (CERT-1, CERT-3), from the program's own form: each newly
     * named becomes the program's, leaving the program that granted it before, and each the caller chose to
     * clear grants by no program, where it is still this program's. One the program granted already is not
     * passed, so it is not written again. Nothing else is read again or cleared. Each is
     * taken for update, in the order of its row key, and only one that changes is written. The caller has
     * its actor set, and runs it in its transaction.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $namedKeys  The row keys of the certifications it grants from now that it did not grant
     *                                before, each not deleted and one the caller may manage.
     * @param  list<int>  $clearedKeys  The row keys of those it granted that it is to stop granting.
     */
    public function setGrantedByProgram(int $programKey, array $namedKeys, array $clearedKeys): void
    {
        $touched = array_values(array_unique([...$namedKeys, ...$clearedKeys]));
        sort($touched);
        foreach ($touched as $key) {
            $locked = $this->locked($key);
            if ($locked === null) {
                continue;
            }
            $locked->program_id = in_array($key, $namedKeys, true) ? $programKey : ($locked->program_id === $programKey ? null : $locked->program_id);
            if ($locked->isDirty()) {
                $locked->save();
            }
        }
    }

    /**
     * Set which certifications a program refreshes (CERT-1, CERT-7), from the program's own form, as
     * {@see setGrantedByProgram()} sets which it grants: each newly named is refreshed by the program, leaving the
     * program that refreshed it before, and each the caller chose to clear is refreshed by no program, where it is
     * still this program's.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $namedKeys  The row keys of the certifications it refreshes from now that it did not refresh
     *                                before, each not deleted and one the caller may manage.
     * @param  list<int>  $clearedKeys  The row keys of those it refreshed that it is to stop refreshing.
     */
    public function setRefreshedByProgram(int $programKey, array $namedKeys, array $clearedKeys): void
    {
        $touched = array_values(array_unique([...$namedKeys, ...$clearedKeys]));
        sort($touched);
        foreach ($touched as $key) {
            $locked = $this->locked($key);
            if ($locked === null) {
                continue;
            }
            $locked->refresher_program_id = in_array($key, $namedKeys, true) ? $programKey : ($locked->refresher_program_id === $programKey ? null : $locked->refresher_program_id);
            if ($locked->isDirty()) {
                $locked->save();
            }
        }
    }

    /**
     * A certification by its public id, deleted or not.
     *
     * @param  string  $publicId  The public id as it arrived.
     */
    public function record(string $publicId): ?Certification
    {
        return PublicId::isWellFormed($publicId) ? Certification::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The first certification by a name that is not deleted; null for none.
     *
     * @param  string  $name  The name.
     */
    public function named(string $name): ?Certification
    {
        return Certification::query()->where('name', $name)->whereNull('retired_at')->orderBy('id')->first();
    }

    /**
     * The certifications not deleted among some public ids, in one statement and with no lock: for a read,
     * which changes nothing and so holds no certification against a grant or a change.
     *
     * @param  list<string>  $publicIds  The public ids as they arrived.
     * @return array<string, Certification> By the public id; an id that names no certification, or one deleted, is left out.
     */
    public function inUseAmong(array $publicIds): array
    {
        $wellFormed = array_values(array_filter($publicIds, static fn (string $publicId): bool => PublicId::isWellFormed($publicId)));
        $found = [];
        foreach ($wellFormed === [] ? [] : Certification::query()->whereIn('public_id', $wellFormed)->whereNull('retired_at')->get() as $certification) {
            $found[$certification->public_id] = $certification;
        }

        return $found;
    }

    /**
     * A certification that is not deleted, by its public id, taken for update until the caller's
     * transaction ends, so it is not deleted or changed while it is granted.
     *
     * @param  string  $publicId  The public id as it arrived.
     * @return ?Certification Null for an id that names no certification, or one deleted.
     */
    public function inUseForUpdate(string $publicId): ?Certification
    {
        $certification = $this->record($publicId);
        $locked = $certification === null ? null : $this->locked($certification->id);

        return $locked !== null && $locked->retired_at === null ? $locked : null;
    }

    /**
     * The query of every certification the list's filters keep, those not deleted or the deleted ones alone, within what the
     * caller reaches, grouped by area: the whole organization's first, then each area by its name and its row key,
     * and within an area by name and then by row key, so the order is total and a page holds whole groups where it
     * can. The area's name and row key are columns of the query, `area_sort_name` and `area_sort_key`, empty and 0
     * for none, so a cursor can page by them. It is the one query of the list and of the certifications' report
     * (REP-3), so a view of the list keeps to what the list does.
     *
     * @param  ?CertificationAuthorization  $authorization  Only those a caller's limits reach; null for every certification.
     * @param  ?bool  $requiredToEnter  Only those that are, or are not, required to enter ({@see requiredToEnter()}); null for either.
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name.
     * @param  ?literal-string  $carries  The SQL condition of the certifications kept by what they carry, over `certifications`; null for any.
     * @param  bool  $retired  Only those deleted; false for only those not deleted.
     * @param  ?int  $documentKey  Only those that carry the document of this row key; null for any.
     * @return Builder<Certification>
     */
    public function listQuery(?CertificationAuthorization $authorization, ?bool $requiredToEnter = null, array $words = [], ?string $carries = null, bool $retired = false, ?int $documentKey = null): Builder
    {
        $query = $this->queryAuthorized($authorization);
        $retired ? $query->whereNotNull('certifications.retired_at') : $query->whereNull('certifications.retired_at');
        foreach ($words as $word) {
            $query->where('certifications.name', 'ilike', '%'.addcslashes($word, '\\%_').'%');
        }
        if ($requiredToEnter !== null) {
            $query->whereIn('certifications.id', self::requiredToEnter(), 'and', ! $requiredToEnter);
        }
        if ($carries !== null) {
            $query->whereRaw($carries);
        }
        if ($documentKey !== null) {
            $query->whereExists(CertificationDocument::query()->whereColumn('certification_documents.certification_id', 'certifications.id')->where('certification_documents.document_id', $documentKey)->toBase());
        }

        $query->leftJoin('areas as certification_area', 'certification_area.id', '=', 'certifications.area_id')
            ->select('certifications.*')
            ->selectRaw("coalesce(certification_area.name, '') as area_sort_name, coalesce(certifications.area_id, 0) as area_sort_key");

        return Certification::query()->fromSub($query, 'certifications')
            ->orderBy('area_sort_name')->orderBy('area_sort_key')->orderBy('name')->orderBy('id');
    }

    /**
     * The certifications a caller's limits reach, deleted ones included: the one query the list reads, and
     * the search's lines read again, so a search finds what the list gives.
     *
     * @param  ?CertificationAuthorization  $authorization  Only those a caller's limits reach; null for every certification.
     * @return Builder<Certification>
     */
    public function queryAuthorized(?CertificationAuthorization $authorization): Builder
    {
        $query = Certification::query();
        if ($authorization !== null) {
            $authorization->keep($query->getQuery(), 'certifications');
        }

        return $query;
    }

    /**
     * The certifications in use that entering requires ({@see requiredToEnter()}), by name and then by row key,
     * as the list of certifications orders them: what the onboarding tool started by itself grants (MEM-22).
     *
     * @return list<Certification>
     */
    public function requiredToEnterInUse(): array
    {
        return array_values(Certification::query()->whereNull('retired_at')->whereIn('id', self::requiredToEnter())->orderBy('name')->orderBy('id')->get()->all());
    }

    /**
     * The certifications required to enter (MEM-5, MEM-22, CERT-2), as one statement for a
     * query to keep to: those an area that is not retired and has no area above it marks as required. A
     * mark on an area inside another, and a certification attached to an area without the mark, are not
     * required to enter.
     *
     * @return Builder<AreaCertification> The certifications' row keys, a certification marked by two areas named twice.
     */
    public static function requiredToEnter(): Builder
    {
        return AreaCertification::query()->select('area_certifications.certification_id')
            ->where('area_certifications.required', true)
            ->whereIn('area_certifications.area_id', Area::query()->select('areas.id')->whereNull('areas.parent_id')->whereNull('areas.retired_at'));
    }

    /**
     * The certifications of some row keys, each once, by key.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, Certification>
     */
    public function byKeys(array $keys): array
    {
        $found = [];
        foreach ($keys === [] ? [] : Certification::query()->whereIn('id', array_values(array_unique($keys)))->get() as $certification) {
            $found[$certification->id] = $certification;
        }

        return $found;
    }

    /**
     * The program that names a certification for its teachers, retired or not (CERT-11); null for none.
     *
     * @param  int  $key  The certification's row key.
     * @return ?int The program's row key.
     */
    public function teachersProgramOf(int $key): ?int
    {
        $program = Program::query()->where('instructor_certification_id', $key)->value('id');

        return $program === null ? null : (int) $program;
    }

    /**
     * The refusal of a change that would delete a certification a program names for its teachers, or have
     * a program grant, refresh or require it.
     *
     * @param  ?string  $field  The field that named a program; null for a deletion.
     */
    public static function forTeachers(?string $field = null): Refusal
    {
        return new Refusal(
            RefusalCode::CertificationInUse,
            $field === null ? 'A program asks this certification of its instructors, so it cannot be deleted.' : 'A program asks this certification of its instructors, so no program can grant, refresh or require it.',
            $field === null ? 'A program names the certification for its teachers.' : "{$field} names a program while a program names the certification for its teachers.",
            $field === null ? [] : [$field => 'Its instructors hold it. Choose another certification for this program.'],
        );
    }

    /**
     * Whether a program may grant, and another refresh, one more certification: each grants and refreshes
     * {@see ProgramCertifications::MOST_GRANTED} at most that are not deleted, as the program's own form holds it.
     * Each program named is taken for update first, so two certifications named for its last place at once are
     * counted one after the other. Asked inside the transaction that then names the programs.
     *
     * @param  ?Program  $program  The program that is to grant it; null for none named.
     * @param  ?Program  $refresher  The program that is to refresh it; null for none named.
     * @param  ?int  $certificationKey  The certification's own row key, which is not counted; null for one being made.
     * @return true|Refusal A refusal with code `invalidArgument` naming `programId` or `refresherProgramId` for a
     *                      program that grants or refreshes the most already.
     */
    public function checkRoomOnPrograms(?Program $program, ?Program $refresher, ?int $certificationKey = null): true|Refusal
    {
        foreach ([['programId', 'program_id', $program, 'grants'], ['refresherProgramId', 'refresher_program_id', $refresher, 'refreshes']] as [$field, $column, $named, $verb]) {
            if ($named === null) {
                continue;
            }
            Program::query()->whereKey($named->id)->lockForUpdate()->first();
            $linked = Certification::query()->where($column, $named->id)->whereNull('retired_at')->when($certificationKey !== null, static fn (Builder $others): Builder => $others->whereKeyNot($certificationKey))->count();
            if ($linked >= ProgramCertifications::MOST_GRANTED) {
                return StandardRefusals::invalidArgument(
                    [$field => "That program {$verb} ".ProgramCertifications::MOST_GRANTED.' certifications already, the most it can. Take one off the program first.'],
                    "{$field} names a program that {$verb} ".ProgramCertifications::MOST_GRANTED.' certifications already.',
                );
            }
        }

        return true;
    }

    /**
     * Whether a change sends any field that, on a certification that carries permissions, only a holder of
     * the global admin permission changes.
     *
     * @param  CertificationChange  $change  What changes.
     */
    private static function sendsGuarded(CertificationChange $change): bool
    {
        return $change->changesValidity || $change->renewalOpensDays !== null || $change->renewableDaysAfterExpiry !== null
            || $change->renewalMethods !== null || $change->changesProgram || $change->changesRefresherProgram || $change->changesArea;
    }

    /**
     * Whether a change sets any of those fields to a value other than the stored one.
     *
     * @param  Certification  $stored  The certification, as stored.
     * @param  CertificationChange  $change  What changes.
     */
    private static function changesGuarded(Certification $stored, CertificationChange $change): bool
    {
        $methods = $change->renewalMethods === null ? null : array_values(array_filter(RenewalMethod::cases(), static fn (RenewalMethod $method): bool => in_array($method, $change->renewalMethods, true)));

        return ($change->changesValidity && $change->validityDays !== $stored->validity_days)
            || ($change->renewalOpensDays !== null && $change->renewalOpensDays !== $stored->renewal_opens_days)
            || ($change->renewableDaysAfterExpiry !== null && $change->renewableDaysAfterExpiry !== $stored->renewable_days_after_expiry)
            || ($methods !== null && $methods !== $stored->renewalMethods())
            || ($change->changesProgram && $change->program?->id !== $stored->program_id)
            || ($change->changesRefresherProgram && $change->refresherProgram?->id !== $stored->refresher_program_id)
            || ($change->changesArea && $change->area?->id !== $stored->area_id);
    }

    /**
     * A certification read again inside the transaction, locked until it ends; null when it is gone.
     *
     * @param  int  $key  Its row key.
     */
    private function locked(int $key): ?Certification
    {
        return Certification::query()->whereKey($key)->lockForUpdate()->first();
    }

    /**
     * Whether an offered row of an item's included units names a certification; false while the
     * migration that lets a row name one is pending.
     *
     * @param  int  $key  The certification's row key.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    private function includedWithItems(int $key): bool
    {
        if (! $this->connections->connection() instanceof Connection) {
            throw new \LogicException('The included units are asked about through one of Laravel\'s connections.');
        }
        if (! $this->connections->connection()->getSchemaBuilder()->hasColumn('item_included_units', 'certification_id')) {
            return false;
        }

        return ItemIncludedUnit::query()->where('certification_id', $key)->where('offered', true)->exists();
    }
}
