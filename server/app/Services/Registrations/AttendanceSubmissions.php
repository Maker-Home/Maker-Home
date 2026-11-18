<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\RegistrationState;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Submitting a class's attendance (docs/design.md EVT-10, CERT-3, POR-12): one act, from the start of its
 * last meeting, that stores its moment on the event and, in the same transaction, gives effect to each
 * completion marked on a registration confirmed ({@see Completions::takeEffect()}). A repeat changes
 * nothing. The event's row is taken for update, so two at once submit once.
 */
final readonly class AttendanceSubmissions
{
    /**
     * @param  ConnectionInterface  $database  The transaction it runs in.
     * @param  EventDays  $days  The moment now.
     * @param  Completions  $completions  Gives effect to each completion.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventDays $days,
        private Completions $completions,
    ) {}

    /**
     * Submit an event's attendance.
     *
     * @param  Event  $event  The event the path names.
     * @param  Person  $by  Who submits it.
     * @return Event|Refusal The event as it now stands, or a refusal: `eventCanceled`; `lastMeetingNotStarted`.
     */
    public function submit(Event $event, Person $by): Event|Refusal
    {
        return $this->database->transaction(function () use ($event, $by): Event|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->attendance_submitted_at !== null) {
                return $locked;
            }
            if ($locked->canceled_at !== null) {
                return EventBook::canceled();
            }
            $now = $this->days->now();
            $lastStart = EventMeeting::query()->where('event_id', $locked->id)->max('starts_at');
            if (! is_string($lastStart) || new \DateTimeImmutable($lastStart) > $now) {
                return new Refusal(RefusalCode::LastMeetingNotStarted, 'The last meeting of this class has not started, so its attendance is not submitted yet.', 'The event\'s last meeting has not started.');
            }
            $locked->attendance_submitted_at = CarbonImmutable::instance($now);
            $locked->save();
            $completed = Registration::query()->where('event_id', $locked->id)->whereNotNull('completed_at')->orderBy('id')->get()->values()->all();
            $earned = $this->completions->earnedOf(array_values(array_map(static fn (Registration $registration): int => $registration->id, $completed)));
            foreach ($completed as $registration) {
                if ($registration->state() === RegistrationState::Confirmed) {
                    $this->completions->takeEffect($registration, $locked, $earned[$registration->id] ?? [], $by, true);
                }
            }

            return $locked;
        });
    }
}
