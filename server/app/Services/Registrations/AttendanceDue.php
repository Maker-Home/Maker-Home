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
 * here, is published and not canceled, has at least one confirmed registration not canceled, whose last
 * meeting ended at least the organization's number of days ago, and whose attendance is not submitted.
 * It is due from the moment that number of days after its last meeting ended, on the organization's
 * calendar. It is worked out each time it is asked, and is due again the moment any of that holds again.
 * An event that had already ended when attendance was first chased was passed over, by a row of
 * `attendance_due_announcements` that says so, and is never due. Nothing is submitted for the event, and
 * nothing an instructor may do ends here.
 */
final readonly class AttendanceDue
{
    /** The name the moment its last meeting ended is selected under. */
    public const string LAST_ENDS_AT = 'last_ends_at';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  SettingsReader  $settings  How many days after its last meeting attendance is due.
     * @param  EventDays  $days  The moment now, and a moment moved by days on the organization's calendar.
     */
    public function __construct(
        private SettingsReader $settings,
        private EventDays $days,
    ) {}

    /**
     * The events whose attendance is due now, each with the moment its last meeting ended selected as
     * {@see LAST_ENDS_AT}, the one due longest first.
     *
     * @return Builder<Event>
     */
    public function events(): Builder
    {
        $lastEnd = '(SELECT max(event_meetings.ends_at) FROM event_meetings WHERE event_meetings.event_id = events.id)';
        $endedBy = CarbonImmutable::instance($this->days->movedByDays($this->days->now(), -$this->dueDays()))->utc()->format(self::MOMENT_FORMAT);

        return Event::query()
            ->select('events.*')
            ->selectRaw("{$lastEnd} AS ".self::LAST_ENDS_AT)
            ->where('events.registration', EventRegistration::Here->value)
            ->whereNotNull('events.published_at')
            ->whereNull('events.canceled_at')
            ->whereNull('events.attendance_submitted_at')
            ->whereRaw("{$lastEnd} <= ?::timestamptz", [$endedBy])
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
            ->orderByRaw(self::LAST_ENDS_AT)
            ->orderBy('events.id');
    }

    /**
     * The moment an event read by {@see events()} came due: the organization's number of days after its
     * last meeting ended.
     *
     * @param  Event  $event  The event, with {@see LAST_ENDS_AT} selected.
     *
     * @throws \LogicException When the event was not read with the moment its last meeting ended.
     */
    public function dueAt(Event $event): \DateTimeImmutable
    {
        $lastEnd = $event->getAttribute(self::LAST_ENDS_AT);
        if (! is_string($lastEnd)) {
            throw new \LogicException('An event whose attendance is due is read with the moment its last meeting ended.');
        }

        return $this->days->movedByDays(CarbonImmutable::parse($lastEnd), $this->dueDays());
    }

    /**
     * How many days after its last meeting ends an event's attendance is due.
     */
    private function dueDays(): int
    {
        return max(1, $this->settings->integer(RegistrationSettings::ATTENDANCE_DUE_DAYS));
    }
}
