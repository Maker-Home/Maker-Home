<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Events\RegistrationState;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Jobs\Registrations\SendRegistrationMessageNotice;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Notifications\MessageWriter;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\Registrations\MessageWindow;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The messages about a registration (docs/design.md EVT-46, P6, P12): the one writer and reader of
 * {@see RegistrationMessage}. A registration's messages are its thread, between its person's side (the
 * person, a guardian, whoever registered and paid for them, and the link that manages it) and the
 * instructors named on its class; an admin who manages events writes to both.
 *
 * The person's side writes while the registration is confirmed, its class names an instructor, and the class's
 * time for messages has not passed: the organization's number of days after its last meeting ends
 * ({@see EventInstructors::messagesEndAt()}). An instructor writes and reads by the reach the permission
 * function gives the two message permissions, until that same moment, whatever the class's attendance. A
 * general event has no instructor, so nobody writes about it. Whether a person may write now, and how many
 * messages a registration has, are worked out when asked and never stored.
 *
 * Two limits hold, on the portal and on a reply alike, counted from the rows written under the lock of the
 * class's event, so two messages at once cannot pass either: a person's number an hour,
 * `rateLimitRegistrationMessagePerHour`, and a class's, all writers together, `eventMessagesPerEventPerHour`.
 * A message written by a person is counted at the door as well ({@see MadeLimit}).
 *
 * Who is told is decided when its notice is sent ({@see RegistrationMessageNotices}), by a job pushed in the
 * transaction that wrote the message, so a message rolled back tells nobody. Each notice's origin is the
 * message's public id, so the row answers who wrote each delivery, and the registration whose thread it is
 * of, for the one list of messages ({@see MessageOriginReader}, MSG-8).
 */
final readonly class RegistrationMessages implements MessageOriginReader
{
    /** An hour, in seconds. */
    private const int HOUR = 3_600;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a message is written in. Its default connection is asked at each call.
     * @param  EventInstructors  $instructors  Who is named on a class, and when its time for messages ends.
     * @param  EventRepository  $events  A class's meetings.
     * @param  EventDays  $days  The moment now, and a moment on the organization's calendar.
     * @param  SettingsReader  $settings  The limits.
     * @param  MadeLimit  $made  Counts a person's message at the door.
     * @param  Dispatcher  $jobs  Pushes the notice of a message.
     * @param  KeyColumns  $keyColumns  Writes who wrote a message.
     * @param  CursorPager  $pager  Pages a thread.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventInstructors $instructors,
        private EventRepository $events,
        private EventDays $days,
        private SettingsReader $settings,
        private MadeLimit $made,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether the person's side may write about each of some registrations now, and until when: confirmed, of a
     * class that names an instructor, and not past the class's time for messages. Read in three statements for
     * them all.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Event>  $events  Their events, by row key.
     * @param  array<int, list<EventMeeting>>  $meetings  Each event's meetings, by its row key.
     * @return array<int, MessageWindow> By the registration's row key.
     */
    public function windowsOf(array $registrations, array $events, array $meetings): array
    {
        $classes = array_values(array_filter($events, static fn (Event $event): bool => $event->course_id !== null));
        $named = $classes === [] ? [] : $this->instructors->of($classes);
        $now = $this->days->now();
        $windows = [];
        foreach ($registrations as $registration) {
            $event = $events[$registration->event_id] ?? null;
            if ($event === null || $event->course_id === null) {
                $windows[$registration->id] = new MessageWindow(false, null);

                continue;
            }
            $until = $this->until($meetings[$event->id] ?? []);
            $open = $registration->state() === RegistrationState::Confirmed && ($named[$event->id] ?? []) !== [] && ($until === null || $now < $until);
            $windows[$registration->id] = new MessageWindow($open, $until);
        }

        return $windows;
    }

    /**
     * Write a message about a registration, inside a transaction of its own, and push its notice.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  Who writes it: a person, or an integration key.
     * @param  RegistrationMessageWrittenAs  $as  What the writer is to the registration now.
     * @param  string  $text  What they wrote, 1 to 4,000 characters, already checked.
     * @param  RegistrationMessageArrivedBy  $arrivedBy  How it arrived.
     * @param  ?Message  $inReplyTo  The notice it answers, for a reply; null otherwise.
     * @param  int  $attachmentsDropped  How many attachments a reply carried, none of which is kept.
     * @return RegistrationMessage|Refusal|RefusalResponse The message. A refusal: `registrationNotValid` for a
     *                                                     registration not confirmed; `messagingClosed` for a
     *                                                     general event, a class that names no instructor, or
     *                                                     one whose time for messages has passed;
     *                                                     `overLimit`, with `Retry-After`, for a writer or a class
     *                                                     over its number in the hour.
     */
    public function write(Registration $registration, ActedBy $by, RegistrationMessageWrittenAs $as, string $text, RegistrationMessageArrivedBy $arrivedBy = RegistrationMessageArrivedBy::Portal, ?Message $inReplyTo = null, int $attachmentsDropped = 0): RegistrationMessage|Refusal|RefusalResponse
    {
        return $this->connections->connection()->transaction(function () use ($registration, $by, $as, $text, $arrivedBy, $inReplyTo, $attachmentsDropped): RegistrationMessage|Refusal|RefusalResponse {
            // The class's event is locked first, so two messages at once are counted one after the other.
            $event = Event::query()->whereKey($registration->event_id)->lockForUpdate()->firstOrFail();
            $locked = Registration::query()->whereKey($registration->id)->firstOrFail();
            $closed = $this->closed($locked, $event);
            if ($closed !== null) {
                return $closed;
            }
            $over = $this->overLimit($event, $by);
            if ($over !== null) {
                return $over;
            }
            $message = new RegistrationMessage([
                'registration_id' => $locked->id,
                ...$this->keyColumns->columns($by, 'registration_messages', 'written'),
                'written_as' => $as,
                'arrived_by' => $arrivedBy,
                'in_reply_to_message_id' => $inReplyTo?->id,
                'text' => $text,
                'attachments_dropped' => $attachmentsDropped,
            ]);
            $message->save();
            if ($by->person !== null) {
                $this->made->countMade(RateLimitClass::RegistrationMessage, $by->person->publicId());
            }
            $this->jobs->dispatch(new SendRegistrationMessageNotice($message->public_id));
            $this->log->info('A message was written about a registration', ['registrationMessageId' => $message->public_id, 'eventRegistrationId' => $locked->public_id, 'writtenAs' => $as->value, 'arrivedBy' => $arrivedBy->value]);

            return $message;
        });
    }

    /**
     * Write the instructor's message to everyone registered into one registration's thread (docs/design.md
     * EVT-11), inside the caller's transaction, which holds the class's event locked and has found the thread
     * open ({@see windowsOf()}). It pushes no notice of its own: the message to the class tells the person's
     * side by its own notice, which names this message as its origin, so a reply comes back into the thread. It
     * counts toward neither number in the hour.
     *
     * @param  Registration  $registration  The registration.
     * @param  ActedBy  $by  Who wrote it: a person, or an integration key.
     * @param  RegistrationMessageWrittenAs  $as  An instructor, or an admin.
     * @param  string  $text  Its words, 1 to 4,000 characters, already checked.
     */
    public function writeClassMessage(Registration $registration, ActedBy $by, RegistrationMessageWrittenAs $as, string $text): RegistrationMessage
    {
        $message = new RegistrationMessage([
            'registration_id' => $registration->id,
            ...$this->keyColumns->columns($by, 'registration_messages', 'written'),
            'written_as' => $as,
            'arrived_by' => RegistrationMessageArrivedBy::ClassMessage,
            'in_reply_to_message_id' => null,
            'text' => $text,
            'attachments_dropped' => 0,
        ]);
        $message->save();

        return $message;
    }

    /**
     * One page of a registration's messages, the newest first.
     *
     * @param  Registration  $registration  The registration.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<RegistrationMessage>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Registration $registration, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = RegistrationMessage::query()->where('registration_id', $registration->id)->orderByDesc('id');

        /** @var Page<RegistrationMessage>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A message by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?RegistrationMessage
    {
        return RegistrationMessage::query()->where('public_id', $publicId)->first();
    }

    /**
     * The registration a message is about.
     *
     * @param  RegistrationMessage  $message  The message.
     */
    public function registrationOf(RegistrationMessage $message): Registration
    {
        return Registration::query()->whereKey($message->registration_id)->firstOrFail();
    }

    /**
     * How many messages each of some registrations has, and when the newest was written, read in one statement.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, array{count: int, last: CarbonImmutable}> By the registration's row key; one with none is left out.
     */
    public function countsOf(array $registrationKeys): array
    {
        if ($registrationKeys === []) {
            return [];
        }
        $counts = [];
        foreach (RegistrationMessage::query()->whereIn('registration_id', $registrationKeys)->groupBy('registration_id')
            ->selectRaw('registration_id, count(*) as written, max(created_at) as last')->toBase()->get() as $row) {
            $counts[(int) $row->registration_id] = ['count' => (int) $row->written, 'last' => CarbonImmutable::parse((string) $row->last)->utc()];
        }

        return $counts;
    }

    /**
     * The people who wrote some messages, read in one statement; a message an integration key wrote has none.
     *
     * @param  list<RegistrationMessage>  $messages  The messages.
     * @return array<int, Person> By the writers' row keys.
     */
    public function peopleWhoWrote(array $messages): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (RegistrationMessage $message): ?int => $message->written_by_person_id, $messages), static fn (?int $key): bool => $key !== null)));

        return $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
    }

    /**
     * Who wrote the messages some notices of a thread sent, each such message by its public id, read in one
     * statement with the registration whose thread it is of: the person or the key that wrote it.
     *
     * @param  list<string>  $origins  The origins, each a message of a thread by its public id.
     * @return array<string, MessageWriter> By origin; one that is no message of a thread is left out.
     */
    #[\Override]
    public function getWriters(array $origins): array
    {
        if ($origins === []) {
            return [];
        }
        $writers = [];
        $rows = RegistrationMessage::query()->join('event_registrations', 'event_registrations.id', '=', 'registration_messages.registration_id')
            ->whereIn('registration_messages.public_id', array_values(array_unique($origins)))
            ->select(['registration_messages.public_id', 'registration_messages.written_by_person_id', 'registration_messages.written_by_integration_key_id', 'event_registrations.public_id as registration_public_id'])
            ->toBase()->get();
        foreach ($rows as $row) {
            $person = $row->written_by_person_id;
            $key = $row->written_by_integration_key_id;
            $writers[(string) $row->public_id] = new MessageWriter($person === null ? null : (int) $person, $key === null ? null : (int) $key, null, (string) $row->registration_public_id);
        }

        return $writers;
    }

    /**
     * The people other than the person registered who wrote for the person's side of a registration's thread.
     *
     * @param  Registration  $registration  The registration.
     * @return list<int> Their row keys, each once.
     */
    public function studentSideWritersOf(Registration $registration): array
    {
        return array_values(array_map(intval(...), RegistrationMessage::query()->where('registration_id', $registration->id)
            ->whereIn('written_as', [RegistrationMessageWrittenAs::Guardian->value, RegistrationMessageWrittenAs::Registrar->value, RegistrationMessageWrittenAs::Student->value])
            ->whereNotNull('written_by_person_id')->where('written_by_person_id', '<>', $registration->person_id)
            ->distinct()->pluck('written_by_person_id')->all()));
    }

    /**
     * Why nobody may write about a registration now, or null: not confirmed, a general event, no instructor
     * named, or the class's time for messages passed.
     *
     * @param  Registration  $registration  The registration, read under its event's lock.
     * @param  Event  $event  Its event.
     */
    private function closed(Registration $registration, Event $event): ?Refusal
    {
        if ($registration->state() !== RegistrationState::Confirmed) {
            return new Refusal(RefusalCode::RegistrationNotValid, "You can't write about a registration that is not confirmed.", 'Messages are written about a confirmed registration alone.');
        }
        if ($event->course_id === null) {
            return new Refusal(RefusalCode::MessagingClosed, "You can't write to an instructor about this event. It has none.", 'A general event has no instructor.');
        }
        if (($this->instructors->of([$event])[$event->id] ?? []) === []) {
            return new Refusal(RefusalCode::MessagingClosed, "You can't write about this class until an instructor is named for it.", 'The class names no instructor.');
        }
        $until = $this->until($this->events->meetingsOf([$event])[$event->id] ?? []);
        if ($until !== null && $this->days->now() >= $until) {
            return new Refusal(RefusalCode::MessagingClosed, "You can't write about this class any more. Messages closed on {$this->days->local($until)->format('l, F j')}.", 'The class\'s time for messages has passed (eventMessageDaysAfterEnd).');
        }

        return null;
    }

    /**
     * The refusal of a writer or a class over its number in the hour, with the seconds until the oldest
     * message of the hour ages out of it; null while under both.
     *
     * @param  Event  $event  The class, locked.
     * @param  ActedBy  $by  Who writes.
     */
    private function overLimit(Event $event, ActedBy $by): ?RefusalResponse
    {
        $now = CarbonImmutable::instance($this->days->now());
        $since = $now->subSeconds(self::HOUR);
        // Message the class is held by its own operation's limit, and counts toward neither number.
        $counted = static fn (): Builder => RegistrationMessage::query()->where('arrived_by', '<>', RegistrationMessageArrivedBy::ClassMessage->value)->where('created_at', '>', $since);
        $ofClass = $counted()->whereIn('registration_id', Registration::query()->where('event_id', $event->id)->select('id'));
        $writer = $by->key === null ? ['written_by_person_id', $by->person?->id] : ['written_by_integration_key_id', $by->key->id];
        $limits = [
            [$counted()->where($writer[0], $writer[1]), $this->mostByWriter(), false],
            [$ofClass, $this->mostByClass(), true],
        ];
        foreach ($limits as [$query, $most, $ofTheClass]) {
            $written = $query->orderBy('created_at')->pluck('created_at')->map(static fn (mixed $at): CarbonImmutable => CarbonImmutable::parse((string) $at))->all();
            $over = self::pastTheHour(array_values($written), $most, $ofTheClass, $now, fn (\DateTimeInterface $moment): \DateTimeImmutable => $this->days->local($moment));
            if ($over !== null) {
                return $over;
            }
        }

        return null;
    }

    /**
     * When a class's time for messages ends: its last meeting's end and the organization's number of days;
     * null for a class with no meeting yet, which has not reached its end.
     *
     * @param  list<EventMeeting>  $meetings  Its meetings.
     */
    private function until(array $meetings): ?\DateTimeImmutable
    {
        $last = null;
        foreach ($meetings as $meeting) {
            if ($last === null || $meeting->ends_at > $last) {
                $last = $meeting->ends_at;
            }
        }

        return $last === null ? null : $this->instructors->messagesEndAt($last);
    }

    /**
     * How many messages one writer writes in an hour at most, never less than one.
     */
    public function mostByWriter(): int
    {
        return max(1, $this->settings->integer(RateLimitSettings::perSource(RateLimitClass::RegistrationMessage)));
    }

    /**
     * How many messages about one class are written in an hour at most, never less than one.
     */
    public function mostByClass(): int
    {
        return max(1, $this->settings->integer(RegistrationSettings::MESSAGES_PER_EVENT_PER_HOUR));
    }

    /**
     * The refusal of a message past a number in the hour, with the seconds until the oldest message of the hour
     * that counts ages out of it; null while under it. The practice class answers by it too (docs/design.md EVT-48).
     *
     * @param  list<\DateTimeImmutable>  $written  When each message of the hour was written, the oldest first.
     * @param  int  $most  The number in the hour.
     * @param  bool  $ofTheClass  Whether the number is the class's; otherwise the writer's.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \Closure(\DateTimeInterface): \DateTimeImmutable  $local  A moment where the organization is.
     */
    public static function pastTheHour(array $written, int $most, bool $ofTheClass, \DateTimeImmutable $now, \Closure $local): ?RefusalResponse
    {
        if (count($written) < $most) {
            return null;
        }
        // Room is made as the oldest of the hour's messages ages out of it.
        $until = $written[count($written) - $most]->modify('+'.self::HOUR.' seconds');
        $words = $ofTheClass ? "You can't send more messages about this class until %s." : "You can't send more messages until %s.";
        $why = $ofTheClass ? 'The class had the most messages in an hour (eventMessagesPerEventPerHour).' : 'The writer wrote the most messages in an hour (rateLimitRegistrationMessagePerHour).';

        return new RefusalResponse(
            new Refusal(StandardRefusals::overLimit()->code, sprintf($words, $local($until)->format('g:i a')), $why.' Retry-After gives the seconds to wait.'),
            ['Retry-After' => (string) max(1, $until->getTimestamp() - $now->getTimestamp())],
        );
    }
}
