<?php

declare(strict_types=1);

namespace App\Models\Certifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\HiddenOutsideLimits;
use App\Enums\AuditClass;
use App\Enums\Catalogue\Area as PermissionArea;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Level;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Courses\Course;
use App\Models\People\WritesMoments;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\CourseChannelRemovalColumn;
use App\Services\Certifications\IdentityCheckColumn;
use App\Support\Areas\AreaChain;
use App\Support\Audit\AuditReference;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\HoldingLimit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A certification as an admin defines it (docs/design.md CERT-1, CERT-6, CERT-7): the record that a person
 * has completed something, such as the table saw or the orientation, by the name an admin typed. It says
 * how long a period lasts, or that it never expires; how long before a period ends renewal opens, and how
 * long after it ends it can still be renewed; which ways renew it; the course that grants it and the one
 * that refreshes it; whether it may be granted by hand; and whether it requires an identity check (CERT-15).
 *
 * It is managed from one area or from none: a holding limited to that area, or to an area above it,
 * reaches it, and one limited to a course reaches it where that course grants or refreshes it (PRM-5).
 * Which area manages it says nothing of what it opens (CERT-2). It is deleted by marking when, and kept,
 * since its holdings name it. Written only through {@see Certifications}.
 *
 * It may carry permissions as a role does (PRM-3): a level in each area, read by {@see levels()}, and the
 * permissions that stand apart, each a {@see CertificationPermissionApart} row, within one of three
 * limits ({@see PermissionsWithin()}). What a holding of it gives is worked out from these facts when
 * asked, never stored. Until the migration that adds them has run, the columns are not there and it
 * carries nothing.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property string $description Plain text, up to 2000 characters; empty for none.
 * @property ?int $area_id The area it is managed from; null for none, which makes it the organization's as a whole.
 * @property ?int $validity_days How many days a period lasts; null where it never expires.
 * @property ?string $validity_applies_from The day, `Y-m-d`, a change of the validity period took effect: no period counts its days from before it. Null where it was never changed.
 * @property int $renewal_opens_days How many days before a period ends renewal opens.
 * @property int $renewable_days_after_expiry How many days after a period ends it can still be renewed, before it lapses.
 * @property bool $renews_by_refresher_course Whether completing its refresher course renews it.
 * @property bool $renews_by_course Whether completing the course that grants it again renews it.
 * @property bool $renews_by_grant Whether a new grant by hand renews it.
 * @property ?int $course_id The course whose completion grants it; null for none.
 * @property ?int $refresher_course_id The course that refreshes it; null for none.
 * @property bool $granted_by_hand Whether a person allowed to may grant it by hand.
 * @property ?bool $requires_id_check Whether it is granted only to a person whose identity check is on record; null while the migration that adds it is pending ({@see IdentityCheckColumn}).
 * @property ?bool $removes_from_course_channel Whether a person whose holding of it expires or is revoked leaves the channel of the course that grants it; null while the migration that adds it is pending ({@see CourseChannelRemovalColumn}).
 * @property ?CarbonImmutable $retired_at When it was deleted; null while it is offered.
 * @property string $members_level
 * @property string $money_level
 * @property string $events_level
 * @property string $certifications_level
 * @property string $access_level
 * @property string $messages_level
 * @property string $reports_level
 * @property string $system_level
 * @property ?string $permissions_within Where the permissions it carries reach: null for everywhere, `area` or `course` ({@see PermissionsWithin}).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Area $area
 * @property-read ?Course $course
 * @property-read ?Course $refresherCourse
 */
#[Table('certifications')]
#[Fillable(['name', 'description', 'area_id', 'validity_days', 'validity_applies_from', 'renewal_opens_days', 'renewable_days_after_expiry', 'renews_by_refresher_course', 'renews_by_course', 'renews_by_grant', 'course_id', 'refresher_course_id', 'granted_by_hand', 'requires_id_check', 'removes_from_course_channel', 'retired_at', 'members_level', 'money_level', 'events_level', 'certifications_level', 'access_level', 'messages_level', 'reports_level', 'system_level', 'permissions_within'])]
final class Certification extends Model implements AuditedRecord, HiddenOutsideLimits
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The days before a period ends that renewal opens, where an admin gives no other figure. */
    public const int RENEWAL_OPENS_DAYS = 60;

    /** The days after a period ends that it can still be renewed, where an admin gives no other figure. */
    public const int RENEWABLE_DAYS_AFTER_EXPIRY = 90;

    /** The chain of the area it is managed from, where a list read it already for a page; null to read it when asked. */
    private ?AreaChain $chainKnown = null;

    /**
     * Each column's audit class: nothing of a definition is secret or names a person.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'validity_days' => AuditClass::Ordinary,
            'validity_applies_from' => AuditClass::Ordinary,
            'renewal_opens_days' => AuditClass::Ordinary,
            'renewable_days_after_expiry' => AuditClass::Ordinary,
            'renews_by_refresher_course' => AuditClass::Ordinary,
            'renews_by_course' => AuditClass::Ordinary,
            'renews_by_grant' => AuditClass::Ordinary,
            'course_id' => AuditClass::Ordinary,
            'refresher_course_id' => AuditClass::Ordinary,
            'granted_by_hand' => AuditClass::Ordinary,
            'requires_id_check' => AuditClass::Ordinary,
            'removes_from_course_channel' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'members_level' => AuditClass::Ordinary,
            'money_level' => AuditClass::Ordinary,
            'events_level' => AuditClass::Ordinary,
            'certifications_level' => AuditClass::Ordinary,
            'access_level' => AuditClass::Ordinary,
            'messages_level' => AuditClass::Ordinary,
            'reports_level' => AuditClass::Ordinary,
            'system_level' => AuditClass::Ordinary,
            'permissions_within' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The column that holds an area's level.
     *
     * @param  PermissionArea  $area  The area.
     */
    public static function levelColumn(PermissionArea $area): string
    {
        return $area->value.'_level';
    }

    /**
     * Its level in each area, as a role's are read.
     *
     * @throws \ValueError When a level column holds no level: it was not read, as while its migration is pending.
     */
    public function levels(): AreaLevels
    {
        $levels = [];
        foreach (PermissionArea::cases() as $area) {
            $levels[$area->value] = Level::from((string) $this->getAttribute(self::levelColumn($area)));
        }

        return new AreaLevels($levels);
    }

    /**
     * Where the permissions it carries reach: null for everywhere; false for a value the code no longer
     * knows, which gives nothing, so a rename never widens it.
     */
    public function permissionsWithin(): PermissionsWithin|false|null
    {
        return $this->permissions_within === null ? null : (PermissionsWithin::tryFrom($this->permissions_within) ?? false);
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'area_id' => AuditReference::toRecord(Area::class),
            'course_id' => AuditReference::toRecord(Course::class),
            'refresher_course_id' => AuditReference::toRecord(Course::class),
        ];
    }

    /**
     * The area it is managed from.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The course whose completion grants it.
     *
     * @return BelongsTo<Course, $this>
     */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * The course that refreshes it.
     *
     * @return BelongsTo<Course, $this>
     */
    public function refresherCourse(): BelongsTo
    {
        return $this->belongsTo(Course::class, 'refresher_course_id');
    }

    /**
     * The ways it may be renewed, in the order of the enum's cases.
     *
     * @return list<RenewalMethod>
     */
    public function renewalMethods(): array
    {
        $on = [
            RenewalMethod::RefresherCourse->value => $this->renews_by_refresher_course,
            RenewalMethod::Course->value => $this->renews_by_course,
            RenewalMethod::Grant->value => $this->renews_by_grant,
        ];

        return array_values(array_filter(RenewalMethod::cases(), static fn (RenewalMethod $method): bool => $on[$method->value]));
    }

    /**
     * Keep the chain of the area it is managed from, read already with the chains of the other certifications of
     * a page, so asking whether it is under a limit reads nothing more.
     *
     * @param  AreaChain  $chain  The chain of its area.
     */
    public function knowChain(AreaChain $chain): void
    {
        $this->chainKnown = $chain;
    }

    /**
     * Whether it is under the limits taken together: a limit to the area it is managed from or to an area
     * above that, or a limit to the course that grants it or the one that refreshes it. One managed from
     * no area and tied to no course is under none, so only a caller who holds the permission for every
     * record reaches it.
     *
     * @param  list<HoldingLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        $names = [];
        if ($this->area_id !== null && $this->area !== null) {
            $chain = $this->chainKnown !== null && ($this->chainKnown->areas[0] ?? null)?->id === $this->area_id ? $this->chainKnown : $this->area->chain();
            foreach ($chain->publicIds() as $areaId) {
                $names[] = new HoldingLimit(HoldingLimitType::Area, $areaId);
            }
        }
        foreach ([$this->course_id === null ? null : $this->course, $this->refresher_course_id === null ? null : $this->refresherCourse] as $course) {
            if ($course !== null) {
                $names[] = new HoldingLimit(HoldingLimitType::Course, $course->public_id);
            }
        }
        foreach ($names as $name) {
            foreach ($limits as $limit) {
                if ($limit->equals($name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'area_id' => 'integer',
            'validity_days' => 'integer',
            'renewal_opens_days' => 'integer',
            'renewable_days_after_expiry' => 'integer',
            'renews_by_refresher_course' => 'boolean',
            'renews_by_course' => 'boolean',
            'renews_by_grant' => 'boolean',
            'course_id' => 'integer',
            'refresher_course_id' => 'integer',
            'granted_by_hand' => 'boolean',
            'requires_id_check' => 'boolean',
            'removes_from_course_channel' => 'boolean',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
