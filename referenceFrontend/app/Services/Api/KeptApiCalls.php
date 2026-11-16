<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Services\Admin\KeptFields;
use App\Support\Api\ApiCallDetail;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;

/**
 * The calls the development bar can open, kept for the session that made them (docs/design.md D275,
 * R665), on a development site alone. Each is kept as the frontend keeps every short-lived thing of a
 * session's apart from its entry ({@see KeptFields}): a file of its own on the frontend's own server,
 * encrypted with the frontend's key, whose name holds its end and a digest of its id, in a folder of its
 * own (config/session.php). The session holds the ids of its calls with their ends, and a call is read
 * only by the session that holds its id, so an id another session names is not found.
 *
 * At most a set number of calls are kept for a session, the oldest dropped first, and each only for a
 * set number of minutes (config/frontend.php). Signing out empties the session, and its calls are then
 * forgotten ({@see forget()}, App\Http\Middleware\CarryApiCalls).
 */
final readonly class KeptApiCalls
{
    /** The session key that holds the ids of the session's kept calls, each with its end. */
    public const string SESSION_KEY = 'mhApiCallsKept';

    /** What each call's id is kept under in the store, before the id. */
    private const string KEY_PREFIX = 'apiCall.';

    /**
     * @param  KeptFields  $store  The store, in the folder of the kept calls.
     * @param  ClockInterface  $clock  When a call is kept, and whether it has run out.
     * @param  int  $most  The most calls kept for one session.
     * @param  int  $minutes  How long each is kept, in minutes.
     */
    public function __construct(
        private KeptFields $store,
        private ClockInterface $clock,
        private int $most,
        private int $minutes,
    ) {}

    /**
     * Keep the calls a request made for its session, dropping the session's oldest past the most kept,
     * and every call of any session whose end has come.
     *
     * @param  Session  $session  The session that made them.
     * @param  array<string, ApiCallDetail>  $calls  What the bar opens of each, by its id.
     */
    public function keep(Session $session, array $calls): void
    {
        $this->store->sweep();
        $listed = $this->listed($session);
        $until = $this->clock->now()->getTimestamp() + $this->minutes * 60;
        foreach ($calls as $id => $call) {
            $this->store->keep(self::KEY_PREFIX.$id, $call->toArray(), $until);
            $listed[$id] = $until;
        }
        while (count($listed) > $this->most) {
            $oldest = (string) array_key_first($listed);
            $this->store->forget(self::KEY_PREFIX.$oldest);
            unset($listed[$oldest]);
        }
        if ($listed === []) {
            $session->forget(self::SESSION_KEY);

            return;
        }
        $session->put(self::SESSION_KEY, $listed);
    }

    /**
     * One call the session keeps, while its end has not come.
     *
     * @param  Session  $session  The session asking.
     * @param  string  $id  The call's id.
     * @return ?ApiCallDetail Null where the session keeps no call of that id, or it has run out.
     */
    public function read(Session $session, string $id): ?ApiCallDetail
    {
        if (! array_key_exists($id, $this->listed($session))) {
            return null;
        }
        $kept = $this->store->read(self::KEY_PREFIX.$id);

        return $kept === null ? null : ApiCallDetail::fromStored($kept);
    }

    /**
     * The ids of the calls a session keeps, oldest first, each with its end, leaving out those whose end
     * has come.
     *
     * @param  Session  $session  The session.
     * @return array<string, int>
     */
    public function listed(Session $session): array
    {
        $now = $this->clock->now()->getTimestamp();
        $stored = $session->get(self::SESSION_KEY);
        $listed = [];
        foreach (is_array($stored) ? $stored : [] as $id => $until) {
            if (is_string($id) && is_int($until) && $until > $now) {
                $listed[$id] = $until;
            }
        }

        return $listed;
    }

    /**
     * Forget calls, whoever kept them: the calls of a session that was signed out.
     *
     * @param  list<string>  $ids  Their ids.
     */
    public function forget(array $ids): void
    {
        foreach ($ids as $id) {
            $this->store->forget(self::KEY_PREFIX.$id);
        }
    }
}
