<?php

declare(strict_types=1);

namespace App\Models\Courses;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\InstructedCourseRecord;
use App\Enums\AuditClass;
use App\Enums\Courses\RosterScope;
use App\Enums\Events\EventAudience;
use App\Models\Certifications\Certification;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Support\Audit\AuditReference;
use App\Support\Events\RosterTypes;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A course: what is taught, and what every class of it shares (docs/design.md EVT-1, EVT-5, R570). What it
 * is: its name and its description as plain text, with its categories as {@see CourseCategoryLink} rows.
 * Its rules, which every class of it follows from the moment they change: who it is for and, as
 * {@see CourseAgeLine} rows, the line for each age band, which together are who can come, and whether the
 * agreements of its place are asked. And what every class of it costs and holds, read from here at each moment, each null
 * where it gives none: a member's price, a nonmember's price and a materials fee, each with its currency,
 * the length of a meeting and the number of seats. Null is not set and zero is free. A class takes, when it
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
 * @property string $description Plain text, every line ended by a line feed.
 * @property ?int $member_price_amount The price for a member at every class of it, in minor units; null for none.
 * @property ?string $member_price_currency Its ISO 4217 code; null exactly where the amount is.
 * @property ?int $nonmember_price_amount The price for a nonmember at every class of it, in minor units; null for none.
 * @property ?string $nonmember_price_currency Its ISO 4217 code; null exactly where the amount is.
 * @property ?int $materials_fee_amount The materials fee of every class of it, in minor units; null for none.
 * @property ?string $materials_fee_currency Its ISO 4217 code; null exactly where the amount is.
 * @property ?int $length_seconds The length of a meeting of every class of it, in seconds; null for none.
 * @property ?int $seats The seats of every class of it; null for no limit.
 * @property EventAudience $audience Who every class of it is for.
 * @property bool $agreements_asked Whether every class of it asks the agreements the place it is held in requires (the course's own documents are asked either way).
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is offered.
 * @property int $access_starts_before_seconds How long before each meeting starts a class's registrations open its places, as a usual arrangement (EVT-34).
 * @property int $access_ends_after_seconds How long after each meeting ends they stop, as a usual arrangement.
 * @property bool $instructor_first_at_outside_doors Whether an outside door waits for an instructor of the class, as a usual arrangement (D122).
 * @property ?int $instructor_certification_id The certification its teachers hold, made with its first instructor; null until then (CERT-11).
 * @property ?string $roster_type The key of the roster type its classes' instructors use, kept as stored though no part declares it any more; null only on a course read while the migration that adds it is pending.
 * @property ?RosterScope $roster_scope Whom its instructors see; null only on a course read while the migration that adds it is pending.
 * @property ?string $seat_tax_class_key The key of the tax class the seat of every class of it is set apart in (PAY-67); null for the class of its type.
 * @property ?string $seat_tax_class_advised_by On whose advice the seat was set apart in that class, which a taxed class requires; null where nobody's was given.
 * @property ?string $materials_fee_tax_class_key The key of the tax class the materials fee of every class of it is set apart in; null for the class of its type.
 * @property ?string $materials_fee_tax_class_advised_by On whose advice the materials fee was set apart in that class; null where nobody's was given.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('courses')]
#[Fillable(['name', 'description', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds', 'seats', 'audience', 'agreements_asked', 'retired_at', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'instructor_certification_id', 'roster_type', 'roster_scope', 'seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'])]
final class Course extends Model implements AuditedRecord, InstructedCourseRecord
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
            'member_price_amount' => AuditClass::Ordinary,
            'member_price_currency' => AuditClass::Ordinary,
            'nonmember_price_amount' => AuditClass::Ordinary,
            'nonmember_price_currency' => AuditClass::Ordinary,
            'materials_fee_amount' => AuditClass::Ordinary,
            'materials_fee_currency' => AuditClass::Ordinary,
            'length_seconds' => AuditClass::Ordinary,
            'seats' => AuditClass::Ordinary,
            'audience' => AuditClass::Ordinary,
            'agreements_asked' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'access_starts_before_seconds' => AuditClass::Ordinary,
            'access_ends_after_seconds' => AuditClass::Ordinary,
            'instructor_first_at_outside_doors' => AuditClass::Ordinary,
            'instructor_certification_id' => AuditClass::Ordinary,
            'roster_type' => AuditClass::Ordinary,
            'roster_scope' => AuditClass::Ordinary,
            'seat_tax_class_key' => AuditClass::Ordinary,
            'seat_tax_class_advised_by' => AuditClass::Ordinary,
            'materials_fee_tax_class_key' => AuditClass::Ordinary,
            'materials_fee_tax_class_advised_by' => AuditClass::Ordinary,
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
     * The price for a member, or null for none.
     */
    public function memberPrice(): ?Money
    {
        return self::money($this->member_price_amount, $this->member_price_currency);
    }

    /**
     * The price for a nonmember, or null for none.
     */
    public function nonmemberPrice(): ?Money
    {
        return self::money($this->nonmember_price_amount, $this->nonmember_price_currency);
    }

    /**
     * The materials fee, or null for none.
     */
    public function materialsFee(): ?Money
    {
        return self::money($this->materials_fee_amount, $this->materials_fee_currency);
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
            'member_price_amount' => 'integer',
            'nonmember_price_amount' => 'integer',
            'materials_fee_amount' => 'integer',
            'length_seconds' => 'integer',
            'seats' => 'integer',
            'audience' => EventAudience::class,
            'roster_scope' => RosterScope::class,
            'agreements_asked' => 'boolean',
            'retired_at' => 'immutable_datetime',
            'access_starts_before_seconds' => 'integer',
            'access_ends_after_seconds' => 'integer',
            'instructor_first_at_outside_doors' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * An amount as two columns hold it: null where the course gives none.
     *
     * @param  ?int  $amount  The minor units.
     * @param  ?string  $currency  The ISO 4217 code.
     */
    private static function money(?int $amount, ?string $currency): ?Money
    {
        return $amount === null || $currency === null ? null : new Money($amount, $currency);
    }
}
