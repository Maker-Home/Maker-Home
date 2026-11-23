<?php

declare(strict_types=1);

namespace App\Models\Events;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\PointedHardwareRecord;
use App\Enums\AuditClass;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\EventState;
use App\Enums\Events\WaitlistMode;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Courses\Course;
use App\Models\People\WritesMoments;
use App\Services\Events\ClassRecords;
use App\Services\Events\EventBook;
use App\Services\Events\EventRules;
use App\Services\Registrations\AttendanceSubmissions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An event on the calendar (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-26, EVT-28, EVT-29, R570): the
 * course it teaches or none, whether it is private, its place, how a person comes, its terms, a note, and
 * the moments it was published, moved and canceled. A general event, which has no course, also holds its
 * title, its text, who it is for, whether it asks the agreements of its place, its prices, its materials fee, its length and
 * its seats, with its age lines as {@see EventAgeLine}s and its categories as {@see EventCategoryLink}s. A
 * class holds none of those, which a constraint holds: they are its course's, and are read from the course
 * ({@see EventRules}), the one reader of them for either, until it is over or canceled. Then they are
 * recorded on it once, with the moment, as its course gave them ({@see ClassRecords}), and are read from
 * the record and never change. Its meetings are
 * {@see EventMeeting}s. What its registrations open is its window and the places of
 * {@see EventAccessArea} and {@see EventAccessTool} rows (EVT-34). Its state is worked out from its moments and whether it is private, never stored.
 * Written only through {@see EventBook}, a class's record through {@see ClassRecords}, and the moment its
 * attendance was submitted through {@see AttendanceSubmissions}.
 *
 * @property int $id
 * @property string $public_id
 * @property ?string $title A general event's; null for a class, whose course's name it answers until it is recorded.
 * @property ?string $description A general event's plain text; null for a class until it is recorded.
 * @property ?int $course_id The row key of the course it teaches; null for a general event.
 * @property ?EventAudience $audience Who a general event is for; null for a class until it is recorded.
 * @property bool $private Whether it is a private use of an area, which holds the area, only the admins see, and is never published.
 * @property ?string $note A word for this one event, plain text; null for none.
 * @property ?EventPlaceType $place_type Null while a draft has no place.
 * @property ?int $area_id The row key of the area it is held in, for a place that is an area.
 * @property ?string $online_link The link of an online event, answered to admins alone.
 * @property ?string $place_words The words of a place elsewhere.
 * @property EventRegistration $registration
 * @property ?int $seat_limit How many people may attend a general event, an instructor never among them; null for no limit, and for a class until it is recorded.
 * @property ?int $member_price_amount A general event's; null for a class, whose course's it answers until it is recorded.
 * @property ?string $member_price_currency
 * @property ?int $nonmember_price_amount A general event's; null for a class until it is recorded.
 * @property ?string $nonmember_price_currency
 * @property ?int $materials_fee_amount A general event's; null for a class until it is recorded.
 * @property int $guest_limit How many guests one registration may bring, as set; taken only while the event qualifies.
 * @property ?string $materials_fee_currency
 * @property ?WaitlistMode $waitlist_mode How its waiting list works, as it states it; null for the organization's default.
 * @property ?int $length_seconds How long a general event's meeting lasts where its end is not given; null for a class until it is recorded.
 * @property ?bool $agreements_asked Whether a general event asks the agreements the place it is held in requires; null for a class until it is recorded.
 * @property ?CarbonImmutable $recorded_at When a class's title, text, categories, who can come, whether agreements are asked, prices, materials fee, length and seats were recorded on it from its course; null while it follows its course, and for a general event.
 * @property ?CarbonImmutable $published_at
 * @property ?CarbonImmutable $moved_at The last move after it was published.
 * @property ?string $move_reason
 * @property ?CarbonImmutable $canceled_at
 * @property ?string $cancel_reason
 * @property ?int $first_of_run_event_id The first event of its run, for a repeat.
 * @property ?string $recurrence The rule its run recurs by, as the calendar standard's text (EVT-15), on a run's first event alone; null for any other, and for a run made before it was kept.
 * @property ?int $cancel_hours_before The hours before its first meeting until which a cancel gives back everything; null for an event made before events stated it, which the settings give.
 * @property ?int $refund_percent_after The share given back after that, in whole percent; null as above.
 * @property ?CarbonImmutable $registration_closes_at When registration closes, where before the first meeting starts; null for at the start.
 * @property int $access_starts_before_seconds How long before each meeting starts its registrations open its places (EVT-34).
 * @property int $access_ends_after_seconds How long after each meeting ends they stop.
 * @property bool $instructor_first_at_outside_doors Whether an outside door waits for an instructor of the class (D122).
 * @property ?CarbonImmutable $attendance_submitted_at When its attendance was submitted, which grants what its completions earned (EVT-10); null until then.
 * @property ?string $seat_tax_class_key The key of the tax class a general event's seat is set apart in (PAY-67); null for the class of its type, and always for a class, whose course's is read.
 * @property ?string $seat_tax_class_advised_by On whose advice its seat was set apart in that class, which a taxed class requires; null where nobody's was given.
 * @property ?string $materials_fee_tax_class_key The key of the tax class a general event's materials fee is set apart in; null for the class of its type, and always for a class.
 * @property ?string $materials_fee_tax_class_advised_by On whose advice its materials fee was set apart in that class; null where nobody's was given.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('events')]
#[Fillable(['title', 'description', 'course_id', 'audience', 'private', 'note', 'place_type', 'area_id', 'online_link', 'place_words', 'registration', 'seat_limit', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds', 'agreements_asked', 'recorded_at', 'published_at', 'moved_at', 'move_reason', 'canceled_at', 'cancel_reason', 'first_of_run_event_id', 'recurrence', 'cancel_hours_before', 'refund_percent_after', 'registration_closes_at', 'guest_limit', 'waitlist_mode', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'attendance_submitted_at', 'seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'])]
final class Event extends Model implements AuditedRecord, PointedHardwareRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of an event is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'title', 'description', 'course_id', 'audience', 'private', 'note', 'place_type', 'area_id', 'online_link', 'place_words', 'registration', 'seat_limit', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'length_seconds', 'agreements_asked', 'recorded_at', 'published_at', 'moved_at', 'move_reason', 'canceled_at', 'cancel_reason', 'first_of_run_event_id', 'recurrence', 'cancel_hours_before', 'refund_percent_after', 'registration_closes_at', 'guest_limit', 'waitlist_mode', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'attendance_submitted_at', 'seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: the course it teaches, the area it holds and the first event of
     * its run.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'course_id' => AuditReference::toRecord(Course::class),
            'area_id' => AuditReference::toRecord(Area::class),
            'first_of_run_event_id' => AuditReference::toRecord(self::class),
        ];
    }

    /**
     * The event its instructors teach: itself ({@see EventInstructor}).
     */
    #[\Override]
    public function instructedEventKey(): int
    {
        return $this->id;
    }

    /**
     * Where it stands: canceled from its moment of canceling, private while it is for nobody but the
     * admins, published from its moment of publishing, and a draft before that.
     */
    public function state(): EventState
    {
        return match (true) {
            $this->canceled_at !== null => EventState::Canceled,
            $this->private => EventState::Private,
            $this->published_at !== null => EventState::Published,
            default => EventState::Draft,
        };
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
            'course_id' => 'integer',
            'audience' => EventAudience::class,
            'private' => 'boolean',
            'place_type' => EventPlaceType::class,
            'area_id' => 'integer',
            'registration' => EventRegistration::class,
            'seat_limit' => 'integer',
            'member_price_amount' => 'integer',
            'nonmember_price_amount' => 'integer',
            'materials_fee_amount' => 'integer',
            'guest_limit' => 'integer',
            'waitlist_mode' => WaitlistMode::class,
            'length_seconds' => 'integer',
            'agreements_asked' => 'boolean',
            'recorded_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'moved_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'first_of_run_event_id' => 'integer',
            'cancel_hours_before' => 'integer',
            'refund_percent_after' => 'integer',
            'registration_closes_at' => 'immutable_datetime',
            'access_starts_before_seconds' => 'integer',
            'access_ends_after_seconds' => 'integer',
            'instructor_first_at_outside_doors' => 'boolean',
            'attendance_submitted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
