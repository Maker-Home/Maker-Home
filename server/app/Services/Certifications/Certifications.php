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
use App\Models\Items\ItemIncludedUnit;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramRequiredCertification;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Documents\AttachedDocuments;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationChange;
use App\Support\Certifications\CertificationDetails;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The certifications as admins define them (docs/design.md CERT-1, CERT-6, CERT-7, CERT-12): the one place
 * a certification is made, changed and deleted, found and listed. Who may do so is the permission
 * function's; each change is audited.
 *
 * A change of the validity period takes effect the day it is made: no period of any holder counts its
 * days from before that day, so nobody's certification runs out the moment its period is shortened. A
 * deleted certification is kept, since its holdings name it: it is still read and listed, takes no change
 * and is granted to nobody. Each change takes the certification's row for update, so two changes of one
 * take turns, and writes nothing where nothing changes. Whether it removes people from its program's channel is written
 * likewise only once its migration has run ({@see ProgramChannelRemovalColumn}) (SLK-12). A certification is made holding no permission, and
 * everywhere, once the migration that lets it carry them has run ({@see PermissionsColumns}); what it
 * carries is set by {@see CertificationPermissions} alone.
 *
 * Of a certification that carries permissions, only a holder of the global admin permission changes how
 * long it lasts or how it is earned, since each can lengthen what it gives (PRM-7, CERT-1): its validity
 * period, its renewal window, the days it can still be renewed, its renewal methods, the programs that
 * grant and refresh it, and the area it belongs to. A change that sends any of these takes the lock
 * every change of a role or a holding takes before the certification's row, as a set of its permissions
 * does, so the two take turns; only a value that differs from the stored one is a change, so a form sent
 * whole by an area's steward still changes the name. Such a change is announced as
 * `certification.permissionsChanged`. Every change and deletion forgets what callers' holdings gave. Its
 * requirements, where sent, are written by {@see CertificationRequirements} under its row's lock; a deleted one
 * keeps them.
 *
 * The certification a class names for its teachers belongs to the area the rule of {@see sharedArea()} gives
 * over the certifications the class grants (CERT-11), and to no other: it is worked out and written by
 * {@see placeForTeachers()}, in the transaction of each change that can move it, and a change never writes the
 * area it names on one.
 */
final readonly class Certifications
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  MembershipDays  $days  The organization's today, the day a change of the validity period takes effect.
     * @param  ProgramChannelRemovalColumn  $programChannelRemovalColumn  Whether a certification says it removes people from its program's channel yet.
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
        private ProgramChannelRemovalColumn $programChannelRemovalColumn,
        private PermissionsColumns $permissionsColumns,
        private CertificationPermissions $permissions,
        private RoleService $roles,
        private GrantsCache $cache,
        private AttachedDocuments $documents,
        private RoleRequirements $neededBy,
        private CertificationRequirements $requirements,
    ) {}

    /**
     * Define a certification. The caller has its actor set.
     *
     * @param  CertificationDetails  $details  What it is.
     */
    public function create(CertificationDetails $details): Certification
    {
        $withRemoval = $this->programChannelRemovalColumn->isThere();
        $withPermissions = $this->permissionsColumns->areThere();

        return $this->connections->connection()->transaction(function () use ($details, $withRemoval, $withPermissions): Certification {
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
            if ($withRemoval) {
                $certification->removes_from_program_channel = $details->removesFromProgramChannel;
            }
            if ($withPermissions) {
                // It holds nothing until a system admin gives it permissions.
                $certification->permissions_within = null;
            }
            $certification->save();
            if ($details->requirements !== []) {
                $this->requirements->set($certification, $details->requirements);
            }
            if ($certification->program_id !== null) {
                $this->placeForTeachers($certification->program_id);
            }

            return $certification;
        });
    }

    /**
     * Change a certification. A validity period sent that differs from the one it has takes effect today.
     * An area sent for one a program names for its teachers is not written: it is placed where the rule puts
     * it, and where a change moves which certifications a program grants, or the area of one it grants, that
     * program's is placed again (CERT-11). The caller has its actor set.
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
     *                               checked. The documents it carries, where sent, replace its whole (CNT-7), and so do
     *                               its requirements (CERT-15).
     */
    public function change(Certification $certification, CertificationChange $change, ?ActedBy $by = null): Certification|Refusal
    {
        $today = $this->days->today();
        $withRemoval = $this->programChannelRemovalColumn->isThere();
        $sendsGuarded = self::sendsGuarded($change) && $this->permissionsColumns->areThere();

        return $this->connections->connection()->transaction(function () use ($certification, $change, $today, $withRemoval, $sendsGuarded, $by): Certification|Refusal {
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
            $teachers = $this->teachersProgramOf($locked->id);
            if ($change->changesArea) {
                // The area of one a program names for its teachers follows what that program grants (CERT-11),
                // so an area's retirement, which moves everything it held, leaves it where the rule puts it.
                $locked->area_id = $teachers === null ? $change->area?->id : $this->areaForTeachersOf($teachers, $locked->id);
            }
            if ($change->changesProgram && $change->program !== null && ProgramRequiredCertification::query()->where('program_id', $change->program->id)->where('certification_id', $locked->id)->exists()) {
                return StandardRefusals::invalidArgument(['programId' => 'That program requires this certification, so it cannot also grant it.'], 'programId names a program that requires this certification before registering.');
            }
            foreach (['programId' => $change->changesProgram ? $change->program : null, 'refresherProgramId' => $change->changesRefresherProgram ? $change->refresherProgram : null] as $field => $named) {
                if ($teachers !== null && $named !== null) {
                    return self::forTeachers($field);
                }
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
            if ($withRemoval && $change->removesFromProgramChannel !== null) {
                $locked->removes_from_program_channel = $change->removesFromProgramChannel;
            }
            if ($change->changesValidity && $change->validityDays !== $locked->validity_days) {
                $locked->validity_days = $change->validityDays;
                $locked->validity_applies_from = $today;
            }
            $placing = $locked->isDirty('area_id') || $locked->isDirty('program_id') ? array_values(array_unique(array_filter([$locked->getOriginal('program_id'), $locked->program_id], static fn (mixed $key): bool => is_int($key)))) : [];
            if ($locked->isDirty()) {
                $locked->save();
            }
            foreach ($placing as $programKey) {
                $this->placeForTeachers($programKey);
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
                if ($locked->program_id !== null) {
                    $this->placeForTeachers($locked->program_id);
                }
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
     * taken for update, in the order of its row key, and only one that changes is written. Where any is, the
     * certification of this program's teachers, and of each program one left, is placed again (CERT-11). The
     * caller has its actor set, and runs it in its transaction.
     *
     * @param  int  $programKey  The program's row key.
     * @param  list<int>  $namedKeys  The row keys of the certifications it grants from now that it did not grant
     *                                before, each not deleted and one the caller may manage.
     * @param  list<int>  $clearedKeys  The row keys of those it granted that it grants no longer.
     */
    public function setGrantedByProgram(int $programKey, array $namedKeys, array $clearedKeys): void
    {
        $touched = array_values(array_unique([...$namedKeys, ...$clearedKeys]));
        sort($touched);
        $placing = [];
        foreach ($touched as $key) {
            $locked = $this->locked($key);
            if ($locked === null) {
                continue;
            }
            $before = $locked->program_id;
            $locked->program_id = in_array($key, $namedKeys, true) ? $programKey : ($locked->program_id === $programKey ? null : $locked->program_id);
            if ($locked->isDirty()) {
                $locked->save();
                $placing[$programKey] = $programKey;
                if ($before !== null) {
                    $placing[$before] = $before;
                }
            }
        }
        ksort($placing);
        foreach ($placing as $placed) {
            $this->placeForTeachers($placed);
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
     * @param  list<int>  $clearedKeys  The row keys of those it refreshed that it refreshes no longer.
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
        return preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1 ? Certification::query()->where('public_id', $publicId)->first() : null;
    }

    /**
     * The first certification by a name that is not deleted; null for none. For the samples, which make
     * their certifications once.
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
        $wellFormed = array_values(array_filter($publicIds, static fn (string $publicId): bool => preg_match('/^[0-9A-Za-z]{22}$/', $publicId) === 1));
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
     * for none, so a cursor can page by them. The list pages it
     * (CertificationList), and the certifications' report reads its rows through it (docs/design.md REP-3), so a view of the list keeps
     * to what the list does.
     *
     * @param  ?CertificationAuthorization  $authorization  Only those a caller's limits reach; null for every certification.
     * @param  ?bool  $requiredToEnter  Only those that are, or are not, required to enter ({@see requiredToEnter()}); null for either.
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name.
     * @param  ?literal-string  $carries  The SQL condition of the certifications kept by what they carry, over `certifications`; null for any.
     * @param  bool  $retired  Only those deleted; false for only those not deleted.
     * @return Builder<Certification>
     */
    public function listQuery(?CertificationAuthorization $authorization, ?bool $requiredToEnter = null, array $words = [], ?string $carries = null, bool $retired = false): Builder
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
     * The certifications required to enter (docs/design.md MEM-5, MEM-22, CERT-2), as one statement for a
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
     * Place the certification a program names for its teachers in the area the rule gives (CERT-11,
     * {@see sharedArea()}), and write it only where it differs. It is taken for update; a program that names
     * none, or one deleted, is left as it is. It runs in the caller's transaction where there is one, and
     * forgets what callers' holdings gave where it moves it. The caller has its actor set.
     *
     * @param  int  $programKey  The program's row key.
     * @return bool Whether it moved.
     */
    public function placeForTeachers(int $programKey): bool
    {
        return $this->connections->connection()->transaction(function () use ($programKey): bool {
            $key = Program::query()->whereKey($programKey)->value('instructor_certification_id');
            $locked = $key === null ? null : $this->locked((int) $key);
            if ($locked === null || $locked->retired_at !== null) {
                return false;
            }
            $area = $this->areaForTeachersOf($programKey, $locked->id);
            if ($locked->area_id === $area) {
                return false;
            }
            $locked->area_id = $area;
            $locked->save();
            $this->cache->forget();

            return true;
        });
    }

    /**
     * Each program that names a certification for its teachers, that certification not deleted, by the
     * program's row key, with the area the rule gives it (CERT-11): what the one-off script that places them
     * shows and moves. Nothing is locked or written.
     *
     * @return list<array{program: int, certification: Certification, area: ?Area}> The certification with its own area loaded, and the area it is to belong to; null for none.
     */
    public function teachersPlacements(): array
    {
        $placements = [];
        foreach (Program::query()->whereNotNull('instructor_certification_id')->orderBy('id')->get(['id', 'instructor_certification_id']) as $program) {
            $certification = Certification::query()->with('area')->whereKey($program->instructor_certification_id)->whereNull('retired_at')->first();
            if ($certification !== null) {
                $area = $this->areaForTeachersOf($program->id, $certification->id);
                $placements[] = ['program' => $program->id, 'certification' => $certification, 'area' => $area === null ? null : Area::query()->find($area)];
            }
        }

        return $placements;
    }

    /**
     * The area the rule gives the certification a program names for its teachers (CERT-11): of the
     * certifications not deleted that the program grants, the area they share ({@see sharedArea()}).
     *
     * @param  int  $programKey  The program's row key.
     * @param  int  $teachersKey  The row key of the certification it names for its teachers, which never counts itself.
     * @return ?int The area's row key; null for none, the whole organization's.
     */
    public function areaForTeachersOf(int $programKey, int $teachersKey): ?int
    {
        /** @var list<?int> $areas */
        $areas = array_values(Certification::query()->where('program_id', $programKey)->whereNull('retired_at')->whereKeyNot($teachersKey)->pluck('area_id')->all());

        return self::sharedArea($areas);
    }

    /**
     * The area of the certification of a class's teachers, given the areas of the certifications the class
     * grants (CERT-11): where every one that has an area is in one area, that area; where they are in
     * several, where none has one, or where the class grants none, no area, the whole organization's.
     *
     * @param  list<?int>  $areaKeys  The row key of the area of each certification the class grants; null for one with none.
     * @return ?int The area's row key, or null for none.
     */
    public static function sharedArea(array $areaKeys): ?int
    {
        $areas = array_values(array_unique(array_filter($areaKeys, static fn (?int $key): bool => $key !== null)));

        return count($areas) === 1 ? $areas[0] : null;
    }

    /**
     * The refusal of a change that names an area for a certification a program names for its teachers,
     * other than the one it belongs to: its area follows the certifications its class grants (CERT-11). The
     * operation asks it before the change, so an area's retirement, which moves what it held, still moves it.
     *
     * @param  Certification  $certification  The certification the path named.
     * @param  bool  $changesArea  Whether the change sends an area.
     * @param  ?Area  $area  The area it sends; null for none.
     * @return ?Refusal A refusal with code `invalidArgument` naming `areaId`, or null.
     */
    public function refusalOfAreaForTeachers(Certification $certification, bool $changesArea, ?Area $area): ?Refusal
    {
        if (! $changesArea || $area?->id === $certification->area_id || $this->teachersProgramOf($certification->id) === null) {
            return null;
        }

        return StandardRefusals::invalidArgument(
            ['areaId' => "You can't set this certification's area. It follows the areas of the certifications its class grants."],
            'areaId names an area for a certification a program names for its teachers, whose area follows what the program grants.',
        );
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
