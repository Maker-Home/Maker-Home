<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Permissions\HoldingsCache;
use App\Contracts\Permissions\NeededByRoles;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Courses\CourseRequiredCertification;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Tools\Tool;
use App\Models\Tools\ToolCertification;
use App\Services\Documents\AttachedDocuments;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Certifications\CertificationChange;
use App\Support\Certifications\CertificationFacts;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The certifications as admins define them (docs/design.md CERT-1, CERT-6, CERT-7, CERT-12): the one place
 * a certification is made, changed and deleted, found and listed. Who may do so is the permission
 * function's; each change is audited.
 *
 * A change of the validity period takes effect the day it is made: no period of any holder counts its
 * days from before that day, so nobody's certification runs out the moment its period is shortened. A
 * deleted certification is kept, since its holdings name it: it is still read and listed, takes no change
 * and is granted to nobody. Each change takes the certification's row for update, so two changes of one
 * take turns, and writes nothing where nothing changes. Whether it requires an identity check is written
 * only once the migration that adds it has run ({@see IdentityCheckColumn}); setting it takes nothing from
 * anyone who holds it already (CERT-15). Whether it removes people from its course's channel is written
 * likewise only once its migration has run ({@see CourseChannelRemovalColumn}) (SLK-12). A certification is made carrying no permission, at no level and
 * everywhere, once the migration that lets it carry them has run ({@see PermissionsColumns}); what it
 * carries is set by {@see CertificationPermissions} alone.
 *
 * Of a certification that carries permissions, only a holder of the global admin permission changes how
 * long it lasts or how it is earned, since each can lengthen what it gives (PRM-7, CERT-1): its validity
 * period, its renewal window, the days it can still be renewed, its renewal methods, the courses that
 * grant and refresh it, and the area it is managed from. A change that sends any of these takes the lock
 * every change of a role or a holding takes before the certification's row, as a set of its permissions
 * does, so the two take turns; only a value that differs from the stored one is a change, so a form sent
 * whole by an area's steward still changes the name. Such a change is announced as
 * `certification.permissionsChanged`. Every change and deletion forgets what callers' holdings gave. Its
 * requirements, where sent, are written by {@see CertificationRequirements} under its row's lock; a deleted one
 * keeps them.
 */
final readonly class Certifications
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  MembershipDays  $days  The organization's today, the day a change of the validity period takes effect.
     * @param  IdentityCheckColumn  $identityCheckColumn  Whether a certification says it requires an identity check yet.
     * @param  CourseChannelRemovalColumn  $courseChannelRemovalColumn  Whether a certification says it removes people from its course's channel yet.
     * @param  PermissionsColumns  $permissionsColumns  Whether a certification keeps what it carries yet.
     * @param  CertificationPermissions  $permissions  Whether one carries permissions, and the guard of a change of one that does.
     * @param  RoleService  $roles  The lock a change of one that carries permissions takes, and whether its caller holds the global admin permission.
     * @param  HoldingsCache  $cache  Forgets what callers' holdings gave, after a change.
     * @param  AttachedDocuments  $documents  Writes the documents one carries.
     * @param  NeededByRoles  $neededBy  The role in use that needs one, which keeps it from deletion and its change to a system admin.
     * @param  CertificationRequirements  $requirements  Writes what a person must have before one is granted to them.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private MembershipDays $days,
        private IdentityCheckColumn $identityCheckColumn,
        private CourseChannelRemovalColumn $courseChannelRemovalColumn,
        private PermissionsColumns $permissionsColumns,
        private CertificationPermissions $permissions,
        private RoleService $roles,
        private HoldingsCache $cache,
        private AttachedDocuments $documents,
        private NeededByRoles $neededBy,
        private CertificationRequirements $requirements,
    ) {}

    /**
     * Define a certification. The caller has its actor set.
     *
     * @param  CertificationFacts  $facts  What it is.
     */
    public function create(CertificationFacts $facts): Certification
    {
        $withColumn = $this->identityCheckColumn->isThere();
        $withRemoval = $this->courseChannelRemovalColumn->isThere();
        $withPermissions = $this->permissionsColumns->areThere();

        return $this->connections->connection()->transaction(function () use ($facts, $withColumn, $withRemoval, $withPermissions): Certification {
            $certification = new Certification([
                'name' => $facts->name,
                'description' => $facts->description,
                'area_id' => $facts->area?->id,
                'validity_days' => $facts->validityDays,
                'validity_applies_from' => null,
                'renewal_opens_days' => $facts->renewalOpensDays,
                'renewable_days_after_expiry' => $facts->renewableDaysAfterExpiry,
                'renews_by_refresher_course' => in_array(RenewalMethod::RefresherCourse, $facts->renewalMethods, true),
                'renews_by_course' => in_array(RenewalMethod::Course, $facts->renewalMethods, true),
                'renews_by_grant' => in_array(RenewalMethod::Grant, $facts->renewalMethods, true),
                'course_id' => $facts->course?->id,
                'refresher_course_id' => $facts->refresherCourse?->id,
                'granted_by_hand' => $facts->grantedByHand,
                'retired_at' => null,
            ]);
            if ($withColumn) {
                $certification->requires_id_check = $facts->requiresIdCheck;
            }
            if ($withRemoval) {
                $certification->removes_from_course_channel = $facts->removesFromCourseChannel;
            }
            if ($withPermissions) {
                // It carries nothing until a system admin gives it permissions.
                foreach (PermissionArea::cases() as $area) {
                    $certification->setAttribute(Certification::levelColumn($area), Level::None->value);
                }
                $certification->permissions_within = null;
            }
            $certification->save();
            if ($facts->requirements !== []) {
                $this->requirements->set($certification, $facts->requirements);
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
     *                               needs (PRM-7), lasts or how it is earned, and for one a role needs of
     *                               whether it is granted by hand, by a caller who does not hold it, `limitNotAllowed` for no area
     *                               on one whose permissions reach its area, `malformed` naming `courseId` for a course that
     *                               requires it before registering, which never also grants it (CERT-5), or
     *                               `certificationInUse` naming `courseId` or `refresherCourseId` for any
     *                               course, while a course names it for its teachers (CERT-11), or
     *                               `unknownReference` naming `documentIds` for a document retired since it was
     *                               checked. The documents it carries, where sent, replace its whole (CNT-7), and so do
     *                               its requirements (CERT-15).
     */
    public function change(Certification $certification, CertificationChange $change, ?ActedBy $by = null): Certification|Refusal
    {
        $today = $this->days->today();
        $withColumn = $this->identityCheckColumn->isThere();
        $withRemoval = $this->courseChannelRemovalColumn->isThere();
        $sendsGuarded = (self::sendsGuarded($change) || $change->grantedByHand !== null) && $this->permissionsColumns->areThere();

        return $this->connections->connection()->transaction(function () use ($certification, $change, $today, $withColumn, $withRemoval, $sendsGuarded, $by): Certification|Refusal {
            if ($sendsGuarded) {
                $this->roles->lock();
            }
            $locked = $this->locked($certification->id);
            if ($locked === null || $locked->retired_at !== null) {
                return StandardRefusals::notFound();
            }
            $changesGuarded = $sendsGuarded && self::changesGuarded($locked, $change);
            $changesHand = $sendsGuarded && $change->grantedByHand !== null && $change->grantedByHand !== $locked->granted_by_hand;
            $carries = $changesGuarded && $this->permissions->carries($locked);
            $neededBy = ! $carries && ($changesGuarded || $changesHand) && $this->neededBy->roleNeeding($locked->id) !== null;
            $guarded = $carries || $neededBy;
            if ($guarded && $this->roles->refusalOfActing($by ?? ActedBy::system()) !== null) {
                return $carries ? CertificationPermissions::onlyASystemAdmin($locked) : CertificationPermissions::onlyASystemAdminForARole($locked);
            }
            if ($carries && $change->changesArea && $change->area === null && $locked->permissionsWithin() === PermissionsWithin::Area) {
                return CertificationPermissions::noAreaToReach();
            }
            foreach (['name' => $change->name, 'description' => $change->description, 'renewal_opens_days' => $change->renewalOpensDays, 'renewable_days_after_expiry' => $change->renewableDaysAfterExpiry, 'granted_by_hand' => $change->grantedByHand] as $column => $value) {
                if ($value !== null) {
                    $locked->setAttribute($column, $value);
                }
            }
            if ($change->changesArea) {
                $locked->area_id = $change->area?->id;
            }
            if ($change->changesCourse && $change->course !== null && CourseRequiredCertification::query()->where('course_id', $change->course->id)->where('certification_id', $locked->id)->exists()) {
                return StandardRefusals::malformed(['courseId' => 'That course requires this certification, so it cannot also grant it.'], 'courseId names a course that requires this certification before registering.');
            }
            $teachers = $this->teachersCourseOf($locked->id);
            foreach (['courseId' => $change->changesCourse ? $change->course : null, 'refresherCourseId' => $change->changesRefresherCourse ? $change->refresherCourse : null] as $field => $named) {
                if ($teachers !== null && $named !== null) {
                    return self::forTeachers($field);
                }
            }
            if ($change->changesCourse) {
                $locked->course_id = $change->course?->id;
            }
            if ($change->changesRefresherCourse) {
                $locked->refresher_course_id = $change->refresherCourse?->id;
            }
            if ($change->renewalMethods !== null) {
                $locked->renews_by_refresher_course = in_array(RenewalMethod::RefresherCourse, $change->renewalMethods, true);
                $locked->renews_by_course = in_array(RenewalMethod::Course, $change->renewalMethods, true);
                $locked->renews_by_grant = in_array(RenewalMethod::Grant, $change->renewalMethods, true);
            }
            if ($withColumn && $change->requiresIdCheck !== null) {
                $locked->requires_id_check = $change->requiresIdCheck;
            }
            if ($withRemoval && $change->removesFromCourseChannel !== null) {
                $locked->removes_from_course_channel = $change->removesFromCourseChannel;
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
     * is one a course not retired requires before registering: setting what they require takes the
     * certification for update too, so the two take turns (CERT-2, CERT-5). One a course only grants or
     * refreshes is deleted and keeps its courses. One a course names for its teachers, retired or not,
     * is refused, since the course's instructors are its holders (CERT-11). One an item's offered row of
     * included units names is refused too, since its holders are given units by it (SVC-11), and so is one
     * a role in use needs, since the role's holders would stop (PRM-7): setting what a role needs holds the
     * certification for share, so the two take turns. The caller has
     * its actor set.
     *
     * @param  Certification  $certification  The certification the path named.
     * @return Certification|Refusal The certification as it now stands, or a refusal with code
     *                               `certificationInUse` while a tool, an area or a course requires it, an
     *                               item includes units with it, a course names it for its teachers, or a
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
            if ($locked->retired_at === null && CourseRequiredCertification::query()->where('certification_id', $locked->id)->whereIn('course_id', Course::query()->whereNull('retired_at')->select('id'))->exists()) {
                return new Refusal(
                    RefusalCode::CertificationInUse,
                    'A course still requires this certification before registering. Remove it from what the course requires first.',
                    'A course still requires the certification before registering.',
                );
            }
            if ($locked->retired_at === null && $this->includedWithItems($locked->id)) {
                return new Refusal(
                    RefusalCode::CertificationInUse,
                    'An item still includes units with this certification. Take it off the item\'s included units first.',
                    'An item\'s included units still name the certification.',
                );
            }
            if ($locked->retired_at === null && $this->teachersCourseOf($locked->id) !== null) {
                return self::forTeachers();
            }
            $role = $locked->retired_at === null ? $this->neededBy->roleNeeding($locked->id) : null;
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
     * Set which certifications a course grants (CERT-1, CERT-3), from the course's own form: each newly
     * named becomes the course's, leaving the course that granted it before, and each the caller chose to
     * clear grants by no course, where it is still this course's. One the course granted already is not
     * passed, so it is not written again. Nothing else is read again or cleared. Each is
     * taken for update, in the order of its row key, and only one that changes is written. The caller has
     * its actor set, and runs it in its transaction.
     *
     * @param  int  $courseKey  The course's row key.
     * @param  list<int>  $namedKeys  The row keys of the certifications it grants from now that it did not grant
     *                                before, each not deleted and one the caller may manage.
     * @param  list<int>  $clearedKeys  The row keys of those it granted that it grants no longer.
     */
    public function setGrantedByCourse(int $courseKey, array $namedKeys, array $clearedKeys): void
    {
        $touched = array_values(array_unique([...$namedKeys, ...$clearedKeys]));
        sort($touched);
        foreach ($touched as $key) {
            $locked = $this->locked($key);
            if ($locked === null) {
                continue;
            }
            $locked->course_id = in_array($key, $namedKeys, true) ? $courseKey : ($locked->course_id === $courseKey ? null : $locked->course_id);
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
     * One page of the certifications, deleted ones included, by name, each filter kept to in the query
     * within what the caller reaches, so a filter narrows the reach and never widens it (ADM-1, API-5).
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?CertificationReach  $reach  Only those a caller's limits reach; null for every certification.
     * @param  ?bool  $requiredToEnter  Only those that are, or are not, required to enter ({@see requiredToEnter()}); null for either.
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name.
     * @param  ?literal-string  $carries  The SQL condition of the certifications kept by what they carry, over `certifications`; null for any.
     * @param  ?bool  $requiresIdentityCheck  Only those that do, or do not, require an identity check (CERT-15); null for either.
     * @return Page<Certification>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, ?CertificationReach $reach, ?bool $requiredToEnter = null, array $words = [], ?string $carries = null, ?bool $requiresIdentityCheck = null): Page|Refusal
    {
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $this->listQuery($reach, $requiredToEnter, $words, $carries, $requiresIdentityCheck);

        /** @var Page<Certification>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The query of every certification the list's filters keep, deleted ones included, within what the
     * caller reaches, by name and then by row key, so the order is total. The list pages it, and the
     * certifications' report reads its rows through it (docs/design.md REP-3), so a view of the list keeps
     * to what the list does.
     *
     * @param  ?CertificationReach  $reach  Only those a caller's limits reach; null for every certification.
     * @param  ?bool  $requiredToEnter  Only those that are, or are not, required to enter ({@see requiredToEnter()}); null for either.
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name.
     * @param  ?literal-string  $carries  The SQL condition of the certifications kept by what they carry, over `certifications`; null for any.
     * @param  ?bool  $requiresIdentityCheck  Only those that do, or do not, require an identity check (CERT-15); null for either.
     * @return Builder<Certification>
     */
    public function listQuery(?CertificationReach $reach, ?bool $requiredToEnter = null, array $words = [], ?string $carries = null, ?bool $requiresIdentityCheck = null): Builder
    {
        $query = $this->reached($reach);
        foreach ($words as $word) {
            $query->where('certifications.name', 'ilike', '%'.addcslashes($word, '\\%_').'%');
        }
        if ($requiredToEnter !== null) {
            $query->whereIn('id', self::requiredToEnter(), 'and', ! $requiredToEnter);
        }
        if ($carries !== null) {
            $query->whereRaw($carries);
        }
        if ($requiresIdentityCheck !== null) {
            // Until the migration that adds the column has run, no certification requires one.
            if ($this->identityCheckColumn->isThere()) {
                $query->where('certifications.requires_id_check', $requiresIdentityCheck);
            } elseif ($requiresIdentityCheck) {
                $query->whereRaw('false');
            }
        }

        return $query->orderBy('name')->orderBy('id');
    }

    /**
     * The certifications a caller's limits reach, deleted ones included: the one query the list reads, and
     * the search's lines read again, so a search finds what the list gives.
     *
     * @param  ?CertificationReach  $reach  Only those a caller's limits reach; null for every certification.
     * @return Builder<Certification>
     */
    public function reached(?CertificationReach $reach): Builder
    {
        $query = Certification::query();
        if ($reach !== null) {
            $reach->keep($query->getQuery(), 'certifications');
        }

        return $query;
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
     * The course that names a certification for its teachers, retired or not (CERT-11); null for none.
     *
     * @param  int  $key  The certification's row key.
     * @return ?int The course's row key.
     */
    public function teachersCourseOf(int $key): ?int
    {
        $course = Course::query()->where('instructor_certification_id', $key)->value('id');

        return $course === null ? null : (int) $course;
    }

    /**
     * The refusal of a change that would delete a certification a course names for its teachers, or have
     * a course grant, refresh or require it.
     *
     * @param  ?string  $field  The field that named a course; null for a deletion.
     */
    public static function forTeachers(?string $field = null): Refusal
    {
        return new Refusal(
            RefusalCode::CertificationInUse,
            $field === null ? 'A course asks this certification of its instructors, so it cannot be deleted.' : 'A course asks this certification of its instructors, so no course can grant, refresh or require it.',
            $field === null ? 'A course names the certification for its teachers.' : "{$field} names a course while a course names the certification for its teachers.",
            $field === null ? [] : [$field => 'Its instructors hold it. Choose another certification for this course.'],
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
            || $change->renewalMethods !== null || $change->changesCourse || $change->changesRefresherCourse || $change->changesArea;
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
            || ($change->changesCourse && $change->course?->id !== $stored->course_id)
            || ($change->changesRefresherCourse && $change->refresherCourse?->id !== $stored->refresher_course_id)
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
