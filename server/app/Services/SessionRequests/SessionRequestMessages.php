<?php

declare(strict_types=1);

namespace App\Services\SessionRequests;

use App\Contracts\Notifications\MessageOriginReader;
use App\Contracts\RateLimits\MadeLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SessionRequests\SessionRequestMessageWrittenAs;
use App\Jobs\SessionRequests\SendSessionRequestMessageNotice;
use App\Models\People\Person;
use App\Models\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequestMessage;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\MessageWriter;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * The messages about a class suggestion (docs/design.md EVT-17, EVT-46, P6, P12): the one writer and reader of
 * {@see SessionRequestMessage}. A suggestion that names an area has one thread, between the person who suggested
 * it and the stewards of its area; an admin who manages every session request writes in it too. A suggestion
 * that names no area, and an ask for a program, have no thread, and the person writes only while the area has a
 * steward ({@see mayMessage()}). A suggestion that ended keeps its thread to read
 * and takes no new message. How many messages a thread holds is worked out when asked, never stored.
 *
 * A person writes a number of messages an hour, the same number as in a registration's thread, counted at the
 * door ({@see MadeLimit}). Who is told is decided when the notice is sent ({@see SessionRequestMessageNotices}), by
 * a job pushed in the transaction that wrote the message, so a message rolled back tells nobody. Each notice's
 * origin is the message's public id, so the one list of messages reads who wrote each delivery
 * ({@see MessageOriginReader}, MSG-8).
 */
final readonly class SessionRequestMessages implements MessageOriginReader
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a message is written in. Its default connection is asked at each call.
     * @param  SessionRequestStewards  $stewards  Whether the area has a steward now, for the person's message.
     * @param  MadeLimit  $made  Counts a person's message at the door.
     * @param  Dispatcher  $jobs  Pushes the notice of a message.
     * @param  KeyColumns  $keyColumns  Writes who wrote a message.
     * @param  CursorPager  $pager  Pages a thread.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private SessionRequestStewards $stewards,
        private MadeLimit $made,
        private Dispatcher $jobs,
        private KeyColumns $keyColumns,
        private CursorPager $pager,
        private LoggerInterface $log,
    ) {}

    /**
     * Write a message about a suggestion, inside a transaction of its own, and push its notice.
     *
     * @param  SessionRequest  $request  The suggestion.
     * @param  ActedBy  $by  Who writes it: a person, or an integration key.
     * @param  SessionRequestMessageWrittenAs  $as  What the writer is to the suggestion now.
     * @param  string  $text  What they wrote, 1 to 4,000 characters, already checked.
     * @return SessionRequestMessage|Refusal The message. A refusal with code `messagingClosed` for a request that
     *                                       names no area, one that ended, or, for the person's message, one
     *                                       whose area has no steward now.
     */
    public function write(SessionRequest $request, ActedBy $by, SessionRequestMessageWrittenAs $as, string $text): SessionRequestMessage|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($request, $by, $as, $text): SessionRequestMessage|Refusal {
            $locked = SessionRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->area_id === null) {
                return new Refusal(RefusalCode::MessagingClosed, "You can't write about this request. It names no area, so it has no steward to write to.", 'Only a suggestion that names an area has a thread.');
            }
            if ($locked->ended_at !== null) {
                return new Refusal(RefusalCode::MessagingClosed, "You can't write about this suggestion any more. It is closed.", 'A suggestion that ended keeps its thread to read and takes no new message.');
            }
            if ($as === SessionRequestMessageWrittenAs::Member && $this->stewards->of($locked) === []) {
                return new Refusal(RefusalCode::MessagingClosed, 'This area has no steward yet.', 'Nobody holds the permission to view session requests limited to the suggestion\'s area, so a message would reach nobody.');
            }
            $message = new SessionRequestMessage([
                'session_request_id' => $locked->id,
                ...$this->keyColumns->columns($by, 'session_request_messages', 'written'),
                'written_as' => $as,
                'text' => $text,
            ]);
            $message->save();
            if ($by->person !== null) {
                $this->made->countMade(RateLimitClass::RegistrationMessage, $by->person->publicId());
            }
            $this->jobs->dispatch(new SendSessionRequestMessageNotice($message->public_id));
            $this->log->info('A message was written about a class suggestion', ['sessionRequestMessageId' => $message->public_id, 'sessionRequestId' => $locked->public_id, 'writtenAs' => $as->value]);

            return $message;
        });
    }

    /**
     * Whether the person who suggested each of some requests may write in its thread now: it names an area, is
     * open, and the area has a steward now. Worked out when asked, never stored.
     *
     * @param  list<SessionRequest>  $requests  The requests.
     * @return array<int, bool> By the request's row key.
     */
    public function mayMessage(array $requests): array
    {
        $stewards = $this->stewards->ofEach(array_values(array_filter($requests, static fn (SessionRequest $request): bool => $request->ended_at === null)));
        $may = [];
        foreach ($requests as $request) {
            $may[$request->id] = ($stewards[$request->id] ?? []) !== [];
        }

        return $may;
    }

    /**
     * One page of a suggestion's messages, the newest first.
     *
     * @param  SessionRequest  $request  The suggestion.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<SessionRequestMessage>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(SessionRequest $request, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = SessionRequestMessage::query()->where('session_request_id', $request->id)->orderByDesc('id');

        /** @var Page<SessionRequestMessage>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * A message by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?SessionRequestMessage
    {
        return SessionRequestMessage::query()->where('public_id', $publicId)->first();
    }

    /**
     * The suggestion a message is about.
     *
     * @param  SessionRequestMessage  $message  The message.
     */
    public function requestOf(SessionRequestMessage $message): SessionRequest
    {
        return SessionRequest::query()->whereKey($message->session_request_id)->firstOrFail();
    }

    /**
     * How many messages each of some suggestions has, read in one statement.
     *
     * @param  list<int>  $requestKeys  The suggestions' row keys.
     * @return array<int, int> By the suggestion's row key; one with none is left out.
     */
    public function countsOf(array $requestKeys): array
    {
        if ($requestKeys === []) {
            return [];
        }
        $counts = [];
        foreach (SessionRequestMessage::query()->whereIn('session_request_id', $requestKeys)->groupBy('session_request_id')
            ->selectRaw('session_request_id, count(*) as written')->toBase()->get() as $row) {
            $counts[(int) $row->session_request_id] = (int) $row->written;
        }

        return $counts;
    }

    /**
     * The people who wrote some messages, read in one statement; a message an integration key wrote has none.
     *
     * @param  list<SessionRequestMessage>  $messages  The messages.
     * @return array<int, Person> By the writers' row keys.
     */
    public function peopleWhoWrote(array $messages): array
    {
        $keys = array_values(array_unique(array_filter(array_map(static fn (SessionRequestMessage $message): ?int => $message->written_by_person_id, $messages), static fn (?int $key): bool => $key !== null)));

        return $keys === [] ? [] : Person::query()->whereIn('id', $keys)->get()->keyBy('id')->all();
    }

    /**
     * Who wrote the messages some notices of a thread sent, each such message by its public id, read in one
     * statement: the person or the key that wrote it.
     *
     * @param  list<string>  $origins  The origins, each a message of a suggestion's thread by its public id.
     * @return array<string, MessageWriter> By origin; one that is no message of such a thread is left out.
     */
    #[\Override]
    public function getWriters(array $origins): array
    {
        if ($origins === []) {
            return [];
        }
        $writers = [];
        foreach (SessionRequestMessage::query()->whereIn('public_id', array_values(array_unique($origins)))->get() as $message) {
            $writers[$message->public_id] = new MessageWriter($message->written_by_person_id, $message->written_by_integration_key_id, null, null);
        }

        return $writers;
    }
}
