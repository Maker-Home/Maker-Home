<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Enums\Events\EventRegistration;
use App\Models\Events\Event;
use App\Services\Events\EventDays;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which events have their attendance due (docs/design.md EVT-24, P6): an event that takes registrations
 * here, is published and not canceled, has at least one confirmed registration not canceled, which ended
 * at least the organization's number of days ago, and whose attendance is not submitted.
 * It is due from the moment that number of days after it ended, on the organization's
 * calendar. It is worked out each time it is asked, and is due again the moment any of that holds again.
 * An event that had already ended when attendance was first chased was passed over, by a row of
 * `attendance_due_announcements` that says so, and is never due. Nothing is submitted for the event, and
 * nothing an instructor may do ends here.
 */
final readonly class AttendanceDue
{
    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  SettingsReader  $settings  How many days after an event ends its attendance is due.
     * @param  EventDays  $days  The moment now, and a moment moved by days on the organization's calendar.
     */
    public function __construct(
        private SettingsReader $settings,
        private EventDays $days,
    ) {}

    /**
     * The events whose attendance is due now, the one due longest first.
     *
     * @return Builder<Event>
     */
    public function events(): Builder
    {
        $endedBy = CarbonImmutable::instance($this->days->movedByDays($this->days->now(), -$this->dueDays()))->utc()->format(self::MOMENT_FORMAT);

        return Event::query()
            ->where('events.registration', EventRegistration::Here->value)
            ->whereNotNull('events.published_at')
            ->whereNull('events.canceled_at')
            ->whereNull('events.attendance_submitted_at')
            ->where('events.ends_at', '<=', $endedBy)
            ->whereExists(static function (QueryBuilder $registrations): void {
                $registrations->selectRaw('1')->from('event_registrations')
                    ->whereColumn('event_registrations.event_id', 'events.id')
                    ->whereNotNull('event_registrations.confirmed_at')
                    ->whereNull('event_registrations.canceled_at');
            })
            ->whereNotExists(static function (QueryBuilder $passedOver): void {
                $passedOver->selectRaw('1')->from('attendance_due_announcements')
                    ->whereColumn('attendance_due_announcements.event_id', 'events.id')
                    ->where('attendance_due_announcements.passed_over', true);
            })
            ->orderBy('events.ends_at')
            ->orderBy('events.id');
    }

    /**
     * The moment an event came due: the organization's number of days after it ended.
     *
     * @param  Event  $event  The event.
     */
    public function dueAt(Event $event): \DateTimeImmutable
    {
        return $this->days->movedByDays($event->ends_at->toDateTimeImmutable(), $this->dueDays());
    }

    /**
     * How many days after it ends an event's attendance is due.
     */
    private function dueDays(): int
    {
        return max(1, $this->settings->integer(RegistrationSettings::ATTENDANCE_DUE_DAYS));
    }
}
