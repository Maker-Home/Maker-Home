<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionDays;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which sessions have their attendance due (docs/design.md EVT-24, P6): a session that takes registrations
 * here, is published and not canceled, has at least one confirmed registration not canceled, which ended
 * at least the organization's number of days ago, and whose attendance is not submitted.
 * It is due from the moment that number of days after it ended, on the organization's
 * calendar. It is worked out each time it is asked, and is due again the moment any of that holds again.
 * A session that had already ended when attendance was first chased was passed over, by a row of
 * `attendance_due_announcements` that says so, and is never due. Nothing is submitted for the session, and
 * nothing an instructor may do ends here.
 */
final readonly class AttendanceDue
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  SettingsReader  $settings  How many days after a session ends its attendance is due.
     * @param  SessionDays  $days  The moment now, and a moment moved by days on the organization's calendar.
     */
    public function __construct(
        private SettingsReader $settings,
        private SessionDays $days,
    ) {}

    /**
     * The sessions whose attendance is due now, the one due longest first.
     *
     * @return Builder<Session>
     */
    public function events(): Builder
    {
        $endedBy = CarbonImmutable::instance($this->days->movedByDays($this->days->now(), -$this->dueDays()))->utc()->format(self::MOMENT_FORMAT);

        return Session::query()
            ->whereIn('sessions.program_id', static fn (QueryBuilder $programs): QueryBuilder => $programs->select('id')->from('programs')->where('registration', SessionRegistration::Here->value))
            ->whereNotNull('sessions.published_at')
            ->whereNull('sessions.canceled_at')
            ->whereNull('sessions.attendance_submitted_at')
            ->where('sessions.ends_at', '<=', $endedBy)
            ->whereExists(static function (QueryBuilder $registrations): void {
                $registrations->selectRaw('1')->from('registrations')
                    ->whereColumn('registrations.session_id', 'sessions.id')
                    ->whereNotNull('registrations.confirmed_at')
                    ->whereNull('registrations.canceled_at');
            })
            ->whereNotExists(static function (QueryBuilder $passedOver): void {
                $passedOver->selectRaw('1')->from('attendance_due_announcements')
                    ->whereColumn('attendance_due_announcements.session_id', 'sessions.id')
                    ->where('attendance_due_announcements.passed_over', true);
            })
            ->orderBy('sessions.ends_at')
            ->orderBy('sessions.id');
    }

    /**
     * The moment a session came due: the organization's number of days after it ended.
     *
     * @param  Session  $session  The session.
     */
    public function dueAt(Session $session): \DateTimeImmutable
    {
        return $this->days->movedByDays($session->ends_at->toDateTimeImmutable(), $this->dueDays());
    }

    /**
     * How many days after it ends a session's attendance is due.
     */
    private function dueDays(): int
    {
        return max(1, $this->settings->integer(RegistrationSettings::ATTENDANCE_DUE_DAYS));
    }
}
