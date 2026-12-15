<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Http\Middleware\CarryApiCalls;
use App\Http\Middleware\TraceRequest;
use App\Support\Api\ApiCallDetail;
use App\Support\Api\ApiCallMasking;
use App\Support\Api\ApiCallRecord;
use App\Support\Api\ServerTiming;
use Illuminate\Http\Client\Response;

/**
 * The calls to the API that one request of the frontend made, for the development bar (docs/design.md
 * D236, R571). It is one for the application and is begun again by each request that runs in a browser's
 * session ({@see CarryApiCalls}), with the calls of the request that redirected to it. Only the recording
 * transport writes here, and only once the log is begun, so a request that is not a browser's, or a
 * command, records nothing.
 *
 * A request in a browser's session begins it keeping: each call it makes is then given an id
 * that cannot be guessed, and what the bar opens of it ({@see ApiCallDetail}) is held here until the
 * request ends, when {@see CarryApiCalls} keeps it for the session where the person has the bar drawn.
 *
 * It holds when the request started, so a call is placed on the request's timeline from the moment it went
 * out, and the length of the request that redirected here, whose calls it carries, so they are placed on
 * that request's own.
 *
 * A call sent alone is recorded here whole ({@see recordAlone()}), by the recorder of the client's calls
 * and by the renewal of the person's token, so its start, its time, its id and the server's account of its
 * time are worked out in one place. A renewal made while a call waits to go out is a call of its own: the
 * call that waited on it is placed after it and given only its own time, so no time is counted twice.
 */
final class ApiCallLog
{
    /** The length of a kept call's id, in random bytes. */
    private const int ID_BYTES = 16;

    /** Whether a request began the log, so its calls are recorded. */
    private bool $begun = false;

    /** Whether this request keeps what the bar opens of each call. */
    private bool $keeping = false;

    /** @var array<string, ApiCallDetail> What the bar opens of each call this request made, by its id. */
    private array $details = [];

    /** @var list<ApiCallRecord> The calls of the request before, which sent the browser here. */
    private array $carried = [];

    /** @var list<ApiCallRecord> The calls this request made, in order. */
    private array $made = [];

    /** How many rounds of calls sent together this request has made. */
    private int $rounds = 0;

    /** When the request started, in seconds since the Unix epoch; null where no request said. */
    private ?float $startedAt = null;

    /** How long the request that redirected here took, in milliseconds; null where it is not known. */
    private ?float $carriedMilliseconds = null;

    /**
     * @param  int  $bodyMostBytes  The bound on a body that is kept, in bytes (config/frontend.php).
     */
    public function __construct(private readonly int $bodyMostBytes = ApiCallMasking::BODY_MOST_BYTES) {}

    /**
     * Begin a request: forget what the last one made, and keep the calls of the one that redirected here.
     *
     * @param  list<ApiCallRecord>  $carried  The calls of the request before.
     * @param  bool  $keeping  Whether the request keeps what the bar opens of each call: true where it
     *                         runs in a browser's session.
     * @param  ?float  $startedAt  When the request started, in seconds since the Unix epoch; null where it
     *                             is not known.
     * @param  ?float  $carriedMilliseconds  How long the request that redirected here took, in
     *                                       milliseconds; null where it is not known.
     */
    public function begin(array $carried, bool $keeping = false, ?float $startedAt = null, ?float $carriedMilliseconds = null): void
    {
        $this->begun = true;
        $this->startedAt = $startedAt;
        $this->carriedMilliseconds = $carriedMilliseconds;
        $this->carried = $carried;
        $this->made = [];
        $this->rounds = 0;
        $this->details = [];
        $this->keeping = $keeping;
    }

    /**
     * Keep nothing more of what the bar opens of this request's calls, as the page that opens a kept call
     * asks, so its own calls never push an older one out.
     */
    public function stopKeeping(): void
    {
        $this->keeping = false;
        $this->details = [];
    }

    /**
     * Add one call this request made, with what the bar opens of it where the request keeps that; nothing
     * where no request began the log.
     *
     * @param  ApiCallRecord  $call  The call.
     * @param  ?ApiCallDetail  $detail  What the bar opens of it; null where it is not made.
     */
    public function record(ApiCallRecord $call, ?ApiCallDetail $detail = null): void
    {
        if (! $this->begun) {
            return;
        }
        if ($this->keeping && $detail !== null) {
            $id = bin2hex(random_bytes(self::ID_BYTES));
            $this->details[$id] = $detail;
            $call = $call->keptAs($id);
        }
        $this->made[] = $call;
    }

    /**
     * Add one call sent alone, worked out from the moment it was handed on and its answer: its start on the
     * request's timeline, its time, the server's id for it, the server's account of its time, and what the
     * bar opens of it where the request keeps that. A call made while this one waited (a renewal of the
     * token) was recorded before it: this one is placed after it and its time is its own, without it.
     *
     * @param  string  $operation  The operation's id; empty where it is not known.
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body as its fields, an opaque body, or null for none.
     * @param  array<string, string>  $headers  The headers it was sent with, as far as they are known.
     * @param  ?Response  $response  The answer; null where the call was not made or not answered, which is
     *                               recorded with status 0 as failed, and kept for nobody to open.
     * @param  float  $startedAt  When it was handed on, in seconds since the Unix epoch.
     * @param  int  $startedNanoseconds  The same moment on the system's monotonic clock, in nanoseconds.
     * @param  int  $madeBefore  How many calls this request had made when it was handed on ({@see madeCount()}).
     */
    public function recordAlone(
        string $operation,
        string $method,
        string $path,
        array $query,
        #[\SensitiveParameter] array|string|null $body,
        #[\SensitiveParameter] array $headers,
        ?Response $response,
        float $startedAt,
        int $startedNanoseconds,
        int $madeBefore,
    ): void {
        $nested = $this->nestedMilliseconds($madeBefore);
        $milliseconds = max(0, intdiv(hrtime(true) - $startedNanoseconds, 1_000_000) - $nested);
        $started = $this->since($startedAt);
        $requestId = $response?->header(TraceRequest::HEADER) ?? '';
        $call = new ApiCallRecord(
            $operation,
            $method,
            $path,
            array_map(strval(...), array_keys($query)),
            $response?->status() ?? 0,
            $response === null ? null : self::refusalCode($response),
            $milliseconds,
            $requestId === '' ? null : $requestId,
            startedMilliseconds: $started === null ? null : $started + $nested,
        );
        if ($response === null) {
            $this->record($call);

            return;
        }
        $this->record($call->timedBy(ServerTiming::read($response->header(ServerTiming::HEADER))), $this->keeping
            ? ApiCallMasking::detail($operation, $method, $path, $query, $body, $headers, $response, $milliseconds, $this->bodyMostBytes)
            : null);
    }

    /**
     * How many calls this request has made until now, to tell later which were made while one waited.
     */
    public function madeCount(): int
    {
        return count($this->made);
    }

    /**
     * The time of the calls made since this request had made some number of them, in whole milliseconds:
     * the time a call or a round waited on calls of their own (a renewal of the token).
     *
     * @param  int  $madeBefore  How many calls it had made ({@see madeCount()}).
     */
    public function nestedMilliseconds(int $madeBefore): int
    {
        return self::waited(array_slice($this->made, $madeBefore));
    }

    /**
     * The refusal's code of an answer in the API's envelope.
     *
     * @param  Response  $response  The answer.
     * @return ?string Null for a success, or an answer that is not the envelope (as OAuth's own refusal).
     */
    public static function refusalCode(Response $response): ?string
    {
        if ($response->successful()) {
            return null;
        }
        $body = json_decode($response->body(), true);
        $code = is_array($body) && is_array($body['error'] ?? null) ? ($body['error']['code'] ?? null) : null;

        return is_string($code) ? $code : null;
    }

    /**
     * Number a round of calls sent together, the next in this request.
     */
    public function nextRound(): int
    {
        return ++$this->rounds;
    }

    /**
     * A moment of this request, in milliseconds from its start.
     *
     * @param  ?float  $at  The moment, in seconds since the Unix epoch.
     * @return ?float Null where the moment, or the request's start, is not known.
     */
    public function since(?float $at): ?float
    {
        return $at === null || $this->startedAt === null ? null : max(0.0, ($at - $this->startedAt) * 1000);
    }

    /**
     * How long this request has run until now, in milliseconds; null where its start is not known.
     */
    public function pageMilliseconds(): ?float
    {
        return $this->since(microtime(true));
    }

    /**
     * How long the request that redirected here took, in milliseconds; null where it is not known.
     */
    public function carriedMilliseconds(): ?float
    {
        return $this->carriedMilliseconds;
    }

    /**
     * How long the page waited for the calls it shows, in whole milliseconds: each call sent alone through
     * the client for its own time, and each round of calls sent together once, for the round's time.
     */
    public function waitedMilliseconds(): int
    {
        return self::waited($this->shown());
    }

    /**
     * How long this request waited for its own calls, in whole milliseconds, reckoned as
     * {@see waitedMilliseconds()} is.
     */
    public function waitedHereMilliseconds(): int
    {
        return self::waited($this->made);
    }

    /**
     * How long a page waited for some calls, in whole milliseconds: each call sent alone for its own time,
     * and each round once, for the round's time.
     *
     * @param  list<ApiCallRecord>  $calls  The calls.
     */
    private static function waited(array $calls): int
    {
        $waited = 0;
        $rounds = [];
        foreach ($calls as $call) {
            if ($call->round === null) {
                $waited += $call->milliseconds;
            } else {
                $rounds[($call->beforeRedirect ? 'before ' : 'here ').$call->round] = $call->roundMilliseconds;
            }
        }

        return $waited + array_sum($rounds);
    }

    /**
     * Whether this request keeps what the bar opens of each call.
     */
    public function keeping(): bool
    {
        return $this->keeping;
    }

    /**
     * The bound on a body that is kept, in bytes.
     */
    public function bodyMostBytes(): int
    {
        return $this->bodyMostBytes;
    }

    /**
     * What the bar opens of each call this request made, by the id it is kept under.
     *
     * @return array<string, ApiCallDetail>
     */
    public function kept(): array
    {
        return $this->details;
    }

    /**
     * The calls this request made, without those carried to it.
     *
     * @return list<ApiCallRecord>
     */
    public function made(): array
    {
        return $this->made;
    }

    /**
     * Every call the page shows: those carried from the request before, then this request's, in order.
     *
     * @return list<ApiCallRecord>
     */
    public function shown(): array
    {
        return [...$this->carried, ...$this->made];
    }
}
