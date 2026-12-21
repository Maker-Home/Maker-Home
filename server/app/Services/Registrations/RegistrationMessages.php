<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Enums\Sessions\RegistrationState;
use App\Jobs\Registrations\SendRegistrationMessageNotice;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Registrations\RegistrationMessage;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionInstructors;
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
 * time for messages has not passed: the organization's number of days after it ends
 * ({@see SessionInstructors::messagesEndAt()}). An instructor writes and reads by the reach the permission
 * function gives the two message permissions, until that same moment, whatever the session's attendance. A
 * session that names no instructor has nobody to write to, so nobody writes about it. Whether a person may write now, and how many
 * messages a registration has, are worked out when asked and never stored.
 *
 * Two limits hold, on the portal and on a reply alike, counted from the rows written under the lock of the
 * class's event, so two messages at once cannot pass either: a person's number an hour,
 * `rateLimitRegistrationMessagePerHour`, and a class's, all writers together, `sessionMessagesPerSessionPerHour`.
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

    /** The most characters of a message's first line a roster's row gives. */
    private const int EXCERPT = 120;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a message is written in. Its default connection is asked at each call.
     * @param  SessionInstructors  $instructors  Who is named on a class, and when its time for messages ends.
     * @param  SessionDays  $days  The moment now, and a moment on the organization's calendar.
     * @param  SettingsReader  $settings  The limits.
     * @param  MadeLimit  $made  Counts a person's message at the door.
     * @param  Dispatcher  $jobs  Pushes the notice of a message.
     * @param  KeyColumns  $keyColumns  Writes who wrote a message.
     * @param  CursorPager  $pager  Pages a thread.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionInstructors $instructors,
        private SessionDays $days,
        private SettingsReader $settings,
        private MadeLimit $made,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether the person's side may write about each of some registrations now, and until when: confirmed, of a
     * class that names an instructor, and not past the session's time for messages. Read in three statements for
     * them all.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @param  array<int, Session>  $sessions  Their sessions, by row key.
     * @return array<int, MessageWindow> By the registration's row key.
     */
    public function windowsOf(array $registrations, array $sessions): array
    {
        $named = $sessions === [] ? [] : $this->instructors->of(array_values($sessions));
        $now = $this->days->now();
        $windows = [];
        foreach ($registrations as $registration) {
            $session = $sessions[$registration->session_id] ?? null;
            if ($session === null) {
                $windows[$registration->id] = new MessageWindow(false, null);

                continue;
            }
            $until = $this->until($session);
            $open = $registration->state() === RegistrationState::Confirmed && ($named[$session->id] ?? []) !== [] && $now < $until;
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
     *                                                     session that names no instructor, or
     *                                                     one whose time for messages has passed;
     *                                                     `overLimit`, with `Retry-After`, for a writer or a class
     *                                                     over its number in the hour.
     */
    public function write(Registration $registration, ActedBy $by, RegistrationMessageWrittenAs $as, string $text, RegistrationMessageArrivedBy $arrivedBy = RegistrationMessageArrivedBy::Portal, ?Message $inReplyTo = null, int $attachmentsDropped = 0): RegistrationMessage|Refusal|RefusalResponse
    {
        return $this->connections->connection()->transaction(function () use ($registration, $by, $as, $text, $arrivedBy, $inReplyTo, $attachmentsDropped): RegistrationMessage|Refusal|RefusalResponse {
            // The class's event is locked first, so two messages at once are counted one after the other.
            $session = Session::query()->whereKey($registration->session_id)->lockForUpdate()->firstOrFail();
            $locked = Registration::query()->whereKey($registration->id)->firstOrFail();
            $closed = $this->closed($locked, $session);
            if ($closed !== null) {
                return $closed;
            }
            $over = $this->overLimit($session, $by);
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
            $this->log->info('A message was written about a registration', ['registrationMessageId' => $message->public_id, 'registrationId' => $locked->public_id, 'writtenAs' => $as->value, 'arrivedBy' => $arrivedBy->value]);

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
    public function writeSessionMessage(Registration $registration, ActedBy $by, RegistrationMessageWrittenAs $as, string $text): RegistrationMessage
    {
        $message = new RegistrationMessage([
            'registration_id' => $registration->id,
            ...$this->keyColumns->columns($by, 'registration_messages', 'written'),
            'written_as' => $as,
            'arrived_by' => RegistrationMessageArrivedBy::SessionMessage,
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
     * How many messages each of some registrations has, when the newest was written, what its writer was to the
     * registration and the first line of its words, and how many are unread to a reader: those of the person's
     * side written after the reader's read mark of the thread, or all of them where the reader has none, never one
     * the reader wrote ({@see RegistrationMessageReadMarks}). Read in one statement.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @param  ?int  $readerKey  The row key of the person reading; null for none, such as an integration key alone, to whom nothing is unread.
     * @return array<int, array{count: int, last: CarbonImmutable, unread: int, lastWrittenAs: RegistrationMessageWrittenAs, lastExcerpt: string}> By the registration's row key; one with none is left out.
     */
    public function countsOf(array $registrationKeys, ?int $readerKey = null): array
    {
        if ($registrationKeys === []) {
            return [];
        }
        $studentSide = array_map(static fn (RegistrationMessageWrittenAs $as): string => $as->value, array_values(array_filter(RegistrationMessageWrittenAs::cases(), static fn (RegistrationMessageWrittenAs $as): bool => $as->isStudentSide())));
        $in = implode(', ', array_fill(0, count($registrationKeys), '?'));
        $sides = implode(', ', array_fill(0, count($studentSide), '?'));
        // The newest message of each thread carries the thread's counts, worked out over the whole thread.
        $rows = $this->connections->connection()->select(
            'SELECT DISTINCT ON (message.registration_id) message.registration_id, message.written_as, message.text,'
            .' count(*) OVER thread AS written, max(message.created_at) OVER thread AS last,'
            .' count(*) FILTER (WHERE ?::bigint IS NOT NULL AND message.written_as IN ('.$sides.')'
            .' AND (message.written_by_person_id IS NULL OR message.written_by_person_id <> ?::bigint)'
            .' AND (mark.read_at IS NULL OR message.created_at > mark.read_at)) OVER thread AS unread'
            .' FROM registration_messages message'
            .' LEFT JOIN registration_message_read_marks mark ON mark.registration_id = message.registration_id AND mark.person_id = ?::bigint'
            .' WHERE message.registration_id IN ('.$in.')'
            .' WINDOW thread AS (PARTITION BY message.registration_id)'
            .' ORDER BY message.registration_id, message.id DESC',
            [$readerKey, ...$studentSide, $readerKey, $readerKey, ...$registrationKeys],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->registration_id] = [
                'count' => (int) $row->written,
                'last' => CarbonImmutable::parse((string) $row->last)->utc(),
                'unread' => (int) $row->unread,
                'lastWrittenAs' => RegistrationMessageWrittenAs::from((string) $row->written_as),
                'lastExcerpt' => self::excerpt((string) $row->text),
            ];
        }

        return $counts;
    }

    /**
     * The first line of a message's words, 120 characters at most.
     *
     * @param  string  $text  Its words.
     */
    public static function excerpt(string $text): string
    {
        $first = trim(preg_split('/\R/u', trim($text), 2)[0] ?? '');

        return mb_strlen($first) > self::EXCERPT ? rtrim(mb_substr($first, 0, self::EXCERPT - 1)).'…' : $first;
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
        $rows = RegistrationMessage::query()->join('registrations', 'registrations.id', '=', 'registration_messages.registration_id')
            ->whereIn('registration_messages.public_id', array_values(array_unique($origins)))
            ->select(['registration_messages.public_id', 'registration_messages.written_by_person_id', 'registration_messages.written_by_integration_key_id', 'registrations.public_id as registration_public_id'])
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
     * Why nobody may write about a registration now, or null: not confirmed, no instructor named, or the
     * session's time for messages passed.
     *
     * @param  Registration  $registration  The registration, read under its session's lock.
     * @param  Session  $session  Its session.
     */
    private function closed(Registration $registration, Session $session): ?Refusal
    {
        if ($registration->state() !== RegistrationState::Confirmed) {
            return new Refusal(RefusalCode::RegistrationNotValid, "You can't write about a registration that is not confirmed.", 'Messages are written about a confirmed registration alone.');
        }
        if (($this->instructors->of([$session])[$session->id] ?? []) === []) {
            return new Refusal(RefusalCode::MessagingClosed, "You can't write about this session until an instructor is named for it.", 'The session names no instructor.');
        }
        $until = $this->until($session);
        if ($this->days->now() >= $until) {
            return new Refusal(RefusalCode::MessagingClosed, "You can't write about this class any more. Messages closed on {$this->days->local($until)->format('l, F j')}.", 'The class\'s time for messages has passed (sessionMessageDaysAfterEnd).');
        }

        return null;
    }

    /**
     * The refusal of a writer or a class over its number in the hour, with the seconds until the oldest
     * message of the hour ages out of it; null while under both.
     *
     * @param  Session  $session  The class, locked.
     * @param  ActedBy  $by  Who writes.
     */
    private function overLimit(Session $session, ActedBy $by): ?RefusalResponse
    {
        $now = CarbonImmutable::instance($this->days->now());
        $since = $now->subSeconds(self::HOUR);
        // Message the session is held by its own operation's limit, and counts toward neither number.
        $counted = static fn (): Builder => RegistrationMessage::query()->where('arrived_by', '<>', RegistrationMessageArrivedBy::SessionMessage->value)->where('created_at', '>', $since);
        $ofSession = $counted()->whereIn('registration_id', Registration::query()->where('session_id', $session->id)->select('id'));
        $writer = $by->key === null ? ['written_by_person_id', $by->person?->id] : ['written_by_integration_key_id', $by->key->id];
        $limits = [
            [$counted()->where($writer[0], $writer[1]), $this->mostByWriter(), false],
            [$ofSession, $this->mostByClass(), true],
        ];
        foreach ($limits as [$query, $most, $ofTheSession]) {
            $written = $query->orderBy('created_at')->pluck('created_at')->map(static fn (mixed $at): CarbonImmutable => CarbonImmutable::parse((string) $at))->all();
            $over = self::pastTheHour(array_values($written), $most, $ofTheSession, $now, fn (\DateTimeInterface $moment): \DateTimeImmutable => $this->days->local($moment));
            if ($over !== null) {
                return $over;
            }
        }

        return null;
    }

    /**
     * When a session's time for messages ends: its end and the organization's number of days.
     *
     * @param  Session  $session  The class.
     */
    private function until(Session $session): \DateTimeImmutable
    {
        return $this->instructors->messagesEndAt($session->ends_at);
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
     * that counts ages out of it; null while under it. The practice session answers by it too (docs/design.md EVT-48).
     *
     * @param  list<\DateTimeImmutable>  $written  When each message of the hour was written, the oldest first.
     * @param  int  $most  The number in the hour.
     * @param  bool  $ofTheSession  Whether the number is the class's; otherwise the writer's.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \Closure(\DateTimeInterface): \DateTimeImmutable  $local  A moment where the organization is.
     */
    public static function pastTheHour(array $written, int $most, bool $ofTheSession, \DateTimeImmutable $now, \Closure $local): ?RefusalResponse
    {
        if (count($written) < $most) {
            return null;
        }
        // Room is made as the oldest of the hour's messages ages out of it.
        $until = $written[count($written) - $most]->modify('+'.self::HOUR.' seconds');
        $words = $ofTheSession ? "You can't send more messages about this class until %s." : "You can't send more messages until %s.";
        $why = $ofTheSession ? 'The class had the most messages in an hour (sessionMessagesPerSessionPerHour).' : 'The writer wrote the most messages in an hour (rateLimitRegistrationMessagePerHour).';

        return new RefusalResponse(
            new Refusal(StandardRefusals::overLimit()->code, sprintf($words, $local($until)->format('g:i a')), $why.' Retry-After gives the seconds to wait.'),
            ['Retry-After' => (string) max(1, $until->getTimestamp() - $now->getTimestamp())],
        );
    }
}
