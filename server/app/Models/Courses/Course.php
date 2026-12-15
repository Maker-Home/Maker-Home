<?php

declare(strict_types=1);

namespace App\Models\Courses;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedCourseRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Courses\RosterScope;
use App\Enums\Events\EventAudience;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\PricingLevel;
use App\Models\People\WritesMoments;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Support\Audit\AuditReference;
use App\Support\Events\RosterTypes;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A course: what is taught, and what every class of it shares (docs/design.md EVT-1, EVT-5, R570). What it
 * is: its name and its description in Markdown (CNT-7), with its categories as {@see CourseCategoryLink} rows.
 * Its rules, which every class of it follows from the moment they change: who it is for and, as
 * {@see CourseAgeLine} rows, the line for each age band, which together are who can come. And what every class of it holds, read from here at each moment, each null
 * where it gives none: the length of a meeting and the number of seats. What a class of it costs is its
 * {@see PricingLevel} rows, which every class of it reads (EVT-43). A class takes, when it
 * is made, what its registrations open (EVT-34), which is always given: the window around each meeting, whether an outside
 * door waits, and the places of {@see CourseAccessArea} and {@see CourseAccessTool} rows. It names the
 * roster type its classes' instructors use, a key of {@see RosterTypes}, and its roster scope, whom they
 * see ({@see RosterScope}). It is retired,
 * never deleted. A course's name is data, never code. Made and changed only through {@see Courses}, and the
 * certification its teachers hold named only by {@see CourseInstructors}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $description Markdown, as a document's text is written (CNT-7), every line ended by a line feed.
 * @property ?int $length_seconds The length of a meeting of every class of it, in seconds; null for none.
 * @property ?int $seats The seats of every class of it; null for no limit.
 * @property ?int $pricing_level_change_hours_before Until how many hours before a class's first meeting a person changes the pricing level of their own registration; null for the setting eventPricingLevelChangeHoursBefore where it allows a change (EVT-44).
 * @property bool $pricing_level_change_allowed Whether a person changes the pricing level of their own registration to a class of it (EVT-44).
 * @property ?int $cancel_hours_before The hours before a class's first meeting until which a cancel gives back everything, which a new class of it starts with; null for the setting (EVT-7).
 * @property ?int $cancellation_fee_percent The cancellation fee after that, in whole percent of what was paid, which a new class of it starts with; null for the setting.
 * @property ?int $registration_closes_hours_before The hours before a class's first meeting at which registration closes, which a new class of it starts with; null for the setting.
 * @property bool $keeps_materials_fee Whether a person's cancel after the full-refund deadline keeps the materials fee (EVT-7).
 * @property ?bool $class_reviews_asked Whether its classes ask their attendees for a review once attendance is handed in (EVT-47); null where it follows the setting classReviewsAsked.
 * @property EventAudience $audience Who every class of it is for.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is offered.
 * @property int $access_starts_before_seconds How long before each meeting starts a class's registrations open its places, as a usual arrangement (EVT-34).
 * @property int $access_ends_after_seconds How long after each meeting ends they stop, as a usual arrangement.
 * @property bool $instructor_first_at_outside_doors Whether an outside door waits for an instructor of the class, as a usual arrangement (D122).
 * @property ?int $instructor_certification_id The certification its teachers hold, made with its first instructor; null until then (CERT-11).
 * @property ?string $roster_type The key of the roster type its classes' instructors use, kept as stored though no part declares it any more; null only on a course read while the migration that adds it is pending.
 * @property ?RosterScope $roster_scope Whom its instructors see; null only on a course read while the migration that adds it is pending.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('courses')]
#[Fillable(['name', 'description', 'length_seconds', 'seats', 'audience', 'retired_at', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'instructor_certification_id', 'roster_type', 'roster_scope', 'pricing_level_change_hours_before', 'pricing_level_change_allowed', 'keeps_materials_fee', 'class_reviews_asked', 'cancel_hours_before', 'cancellation_fee_percent', 'registration_closes_hours_before'])]
final class Course extends Model implements AuditedRecord, InstructedCourseRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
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
            'length_seconds' => AuditClass::Ordinary,
            'seats' => AuditClass::Ordinary,
            'audience' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'access_starts_before_seconds' => AuditClass::Ordinary,
            'access_ends_after_seconds' => AuditClass::Ordinary,
            'instructor_first_at_outside_doors' => AuditClass::Ordinary,
            'instructor_certification_id' => AuditClass::Ordinary,
            'roster_type' => AuditClass::Ordinary,
            'roster_scope' => AuditClass::Ordinary,
            'pricing_level_change_hours_before' => AuditClass::Ordinary,
            'pricing_level_change_allowed' => AuditClass::Ordinary,
            'keeps_materials_fee' => AuditClass::Ordinary,
            'class_reviews_asked' => AuditClass::Ordinary,
            'cancel_hours_before' => AuditClass::Ordinary,
            'cancellation_fee_percent' => AuditClass::Ordinary,
            'registration_closes_hours_before' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['instructor_certification_id' => AuditReference::toRecord(Certification::class)];
    }

    /**
     * The name names the course in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['name'];
    }

    /**
     * The course itself, whose list of instructors schedules its classes (EVT-11).
     */
    #[\Override]
    public function instructedCourseKey(): int
    {
        return $this->id;
    }

    /**
     * Whom its instructors see, as stored: `registered` for a course read while the migration that adds
     * it is pending.
     */
    public function rosterScope(): RosterScope
    {
        return $this->roster_scope ?? RosterScope::Registered;
    }

    /**
     * How long a class of it runs, in seconds, or null where it is not set.
     */
    public function lengthSeconds(): ?int
    {
        return $this->length_seconds;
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
            'length_seconds' => 'integer',
            'seats' => 'integer',
            'pricing_level_change_hours_before' => 'integer',
            'pricing_level_change_allowed' => 'boolean',
            'cancel_hours_before' => 'integer',
            'cancellation_fee_percent' => 'integer',
            'registration_closes_hours_before' => 'integer',
            'keeps_materials_fee' => 'boolean',
            'class_reviews_asked' => 'boolean',
            'audience' => EventAudience::class,
            'roster_scope' => RosterScope::class,
            'retired_at' => 'immutable_datetime',
            'access_starts_before_seconds' => 'integer',
            'access_ends_after_seconds' => 'integer',
            'instructor_first_at_outside_doors' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
