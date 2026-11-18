<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\EventGround\RegistrationState;
use App\Jobs\Registrations\SendRegistrationNotice;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Submitting a class's attendance (docs/design.md EVT-10, CERT-3, POR-12): one act, from the start of its
 * last meeting, that stores its moment on the event and, in the same transaction, gives effect to each
 * completion marked on a registration confirmed and checked in at a meeting ({@see Completions::takeEffect()}).
 * Each later registration that rested on the class and needs a certification its person was not marked as
 * having earned there is told so, by a job pushed in the same transaction (CERT-5). A repeat changes
 * nothing. The event's row is taken for update, so two at once submit once, and a mark, which takes it
 * for share, waits for the submission or the submission for it.
 */
final readonly class AttendanceSubmissions
{
    /**
     * @param  ConnectionInterface  $database  The transaction it runs in.
     * @param  EventDays  $days  The moment now.
     * @param  Completions  $completions  Gives effect to each completion.
     * @param  CertificationsOnTheWay  $onItsWay  The later registrations that rested on the class and need what was not earned there.
     * @param  Dispatcher  $jobs  Pushes the notice to each of them.
     */
    public function __construct(
        private ConnectionInterface $database,
        private EventDays $days,
        private Completions $completions,
        private CertificationsOnTheWay $onItsWay,
        private Dispatcher $jobs,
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
            // Only a registration checked in at a meeting completes, whatever its mark says.
            $completed = Registration::query()->where('event_id', $locked->id)->whereNotNull('completed_at')
                ->whereExists(static function (QueryBuilder $checkIns): void {
                    $checkIns->from('event_check_ins')->whereColumn('event_check_ins.event_registration_id', 'event_registrations.id')->whereNotNull('event_check_ins.checked_in_at');
                })->orderBy('id')->get()->values()->all();
            $earned = $this->completions->earnedOf(array_values(array_map(static fn (Registration $registration): int => $registration->id, $completed)));
            foreach ($completed as $registration) {
                if ($registration->state() === RegistrationState::Confirmed) {
                    $this->completions->takeEffect($registration, $locked, $earned[$registration->id] ?? [], $by);
                }
            }
            foreach ($this->onItsWay->notEarnedAt($locked) as [$later, $earlier]) {
                $this->jobs->dispatch(new SendRegistrationNotice(RegistrationNotices::NOT_EARNED, $later->public_id, $earlier->public_id));
            }

            return $locked;
        });
    }
}
