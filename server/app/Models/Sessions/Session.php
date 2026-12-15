<?php

declare(strict_types=1);

namespace App\Models\Sessions;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\PointedHardwareRecord;
use App\Enums\AuditClass;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\SessionPlaceType;
use App\Enums\Sessions\SessionRegistration;
use App\Enums\Sessions\SessionState;
use App\Enums\Sessions\WaitlistMode;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Sessions\SessionRecords;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A session: one dated sitting of a program (docs/design.md EVT-1, EVT-5, EVT-8, EVT-12, EVT-26, EVT-28,
 * EVT-29, R570): the {@see Program} it is of, which it always names, whether it is private, its start and
 * its end, its place, whose areas are its {@see SessionArea} rows, how a person comes, its terms, a note, and
 * the moments it was published, moved and canceled. Its title, text, who can come, seats and pricing levels
 * are its program's, read from the program ({@see SessionRules}), the one reader of them, until it is over or
 * canceled. Then they are recorded on it once, with the moment, as its program gave them
 * ({@see SessionRecords}), and are read from the record and never change. What its registrations open is its
 * window and the places of {@see SessionAccessArea} and {@see SessionAccessTool} rows (EVT-34). Its state is
 * worked out from its moments and whether it is private, never stored. Written only through
 * {@see SessionRepository}, its record through {@see SessionRecords}, and the moment its attendance was
 * submitted through {@see AttendanceSubmissions}.
 *
 * @property int $id
 * @property string $public_id
 * @property ?string $title The name it ran under, recorded once it is over or canceled; null until then.
 * @property ?string $description Its program's text as it ran, in Markdown (CNT-7); null until it is recorded.
 * @property int $program_id The row key of its program.
 * @property ?ProgramAudience $audience Who it was for; null until it is recorded.
 * @property bool $private Whether it is a private use of an area, which holds the area, only the admins see, and is never published.
 * @property ?string $note A word for this one session, plain text, shown beneath its program's description; null for none.
 * @property CarbonImmutable $starts_at Its start, a moment in UTC.
 * @property CarbonImmutable $ends_at Its end, later than its start; its length is its end less its start.
 * @property ?SessionPlaceType $place_type Null while a draft has no place.
 * @property ?string $online_link The link of an online session, answered to admins alone.
 * @property ?string $place_words The words of a place elsewhere.
 * @property SessionRegistration $registration
 * @property ?int $seat_limit How many people could attend, an instructor never among them, as it ran; null for no limit, and until it is recorded.
 * @property int $guest_limit How many guests one registration may bring, as set; taken only while the session qualifies.
 * @property ?WaitlistMode $waitlist_mode How its waiting list works, as it states it; null for the organization's default.
 * @property ?CarbonImmutable $recorded_at When its title, text, who can come and seats were recorded on it from its program; null while it follows its program.
 * @property ?CarbonImmutable $published_at
 * @property ?CarbonImmutable $moved_at The last move after it was published.
 * @property ?string $move_reason
 * @property ?CarbonImmutable $canceled_at
 * @property ?string $cancel_reason
 * @property ?int $first_of_run_session_id The first session of its run, for a repeat.
 * @property ?string $recurrence The rule its run recurs by, as the calendar standard's text (EVT-15), on a run's first session alone; null for any other.
 * @property ?int $cancel_hours_before The hours before it starts until which a cancel gives back everything; null for the setting sessionCancelHoursBefore.
 * @property ?int $cancellation_fee_percent The cancellation fee after that, in whole percent of what was paid; null for the setting sessionCancellationFeePercent.
 * @property ?int $registration_closes_hours_before How many hours before it starts registration closes; null for the setting sessionRegistrationClosesHoursBefore.
 * @property int $access_starts_before_seconds How long before it starts its registrations open its places (EVT-34).
 * @property int $access_ends_after_seconds How long after it ends they stop.
 * @property bool $instructor_first_at_outside_doors Whether an outside door waits for an instructor of the session (D122).
 * @property ?CarbonImmutable $attendance_submitted_at When its attendance was submitted, which grants what its completions earned (EVT-10); null until then.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('sessions')]
#[Fillable(['title', 'description', 'program_id', 'audience', 'private', 'note', 'starts_at', 'ends_at', 'place_type', 'online_link', 'place_words', 'registration', 'seat_limit', 'recorded_at', 'published_at', 'moved_at', 'move_reason', 'canceled_at', 'cancel_reason', 'first_of_run_session_id', 'recurrence', 'cancel_hours_before', 'cancellation_fee_percent', 'registration_closes_hours_before', 'guest_limit', 'waitlist_mode', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'attendance_submitted_at'])]
final class Session extends Model implements AuditedRecord, PointedHardwareRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a session is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'title', 'description', 'program_id', 'audience', 'private', 'note', 'starts_at', 'ends_at', 'place_type', 'online_link', 'place_words', 'registration', 'seat_limit', 'recorded_at', 'published_at', 'moved_at', 'move_reason', 'canceled_at', 'cancel_reason', 'first_of_run_session_id', 'recurrence', 'cancel_hours_before', 'cancellation_fee_percent', 'registration_closes_hours_before', 'guest_limit', 'waitlist_mode', 'access_starts_before_seconds', 'access_ends_after_seconds', 'instructor_first_at_outside_doors', 'attendance_submitted_at', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: the program it teaches and the first session of its run.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'program_id' => AuditReference::toRecord(Program::class),
            'first_of_run_session_id' => AuditReference::toRecord(self::class),
        ];
    }

    /**
     * The session its instructors teach: itself ({@see SessionInstructor}).
     */
    #[\Override]
    public function instructedSessionKey(): int
    {
        return $this->id;
    }

    /**
     * Where it stands: canceled from its moment of canceling, private while it is for nobody but the
     * admins, published from its moment of publishing, and a draft before that.
     */
    public function state(): SessionState
    {
        return match (true) {
            $this->canceled_at !== null => SessionState::Canceled,
            $this->private => SessionState::Private,
            $this->published_at !== null => SessionState::Published,
            default => SessionState::Draft,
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
            'program_id' => 'integer',
            'audience' => ProgramAudience::class,
            'private' => 'boolean',
            'place_type' => SessionPlaceType::class,
            'registration' => SessionRegistration::class,
            'seat_limit' => 'integer',
            'guest_limit' => 'integer',
            'waitlist_mode' => WaitlistMode::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'recorded_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'moved_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'first_of_run_session_id' => 'integer',
            'cancel_hours_before' => 'integer',
            'cancellation_fee_percent' => 'integer',
            'registration_closes_hours_before' => 'integer',
            'access_starts_before_seconds' => 'integer',
            'access_ends_after_seconds' => 'integer',
            'instructor_first_at_outside_doors' => 'boolean',
            'attendance_submitted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
