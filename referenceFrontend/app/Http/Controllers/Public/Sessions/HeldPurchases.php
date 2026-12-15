<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\Services\Checkout\CheckoutSessions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;

/**
 * The seats this browser holds at a session, for the nonmember's side of its panel (docs/design.md EVT-4,
 * EVT-6): the purchase that pressing "Continue" started, by its session, with the purchase's secret, how
 * many children it registers and the email address typed, kept in the session store on the frontend's own
 * server and encrypted, as a checkout's is (SEC-19). The browser never holds the secret. Of what the
 * person typed only the email address is kept, so the step that says they are registered can name where
 * the confirmation went: the purchase carries no field of a person, and its own read says how it stands. A purchase is forgotten once it is canceled or run out, and the oldest goes
 * first where a browser holds more than a few. One completed, or paid and not given, is drawn as that for
 * a while from its first such draw ({@see SETTLED_SECONDS}) and then forgotten, or at once by a press that
 * says the person is done with it. The checkouts begun for the session go with it.
 */
final readonly class HeldPurchases
{
    /** The session key the purchases are kept under, by their session's id. */
    public const string SESSION = 'events.purchases';

    /** The most purchases one browser keeps at once; the oldest goes first. */
    public const int MOST = 5;

    /** How long a purchase completed, or paid and not given, is drawn as that from its first such draw, in seconds. */
    public const int SETTLED_SECONDS = 1800;

    /**
     * @param  Session  $session  The session store.
     * @param  CheckoutSessions  $checkouts  The checkouts begun for a session, which go with its purchase.
     * @param  UrlGenerator  $urls  The session's page, which those checkouts go back to.
     */
    public function __construct(
        private Session $session,
        private CheckoutSessions $checkouts,
        private UrlGenerator $urls,
    ) {}

    /**
     * Keep the purchase just started for a session, in place of one kept before for it.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  The purchase's secret, shown once when it was started.
     * @param  int  $children  How many children it registers, so the step can say whom each agreement is
     *                         for without keeping a name.
     * @param  ?string  $email  The email address typed; null for a buyer signed in, who typed none.
     */
    public function keep(string $sessionId, string $purchaseId, #[\SensitiveParameter] string $secret, int $children, ?string $email): void
    {
        $kept = $this->all();
        unset($kept[$sessionId]);
        $kept[$sessionId] = ['purchaseId' => $purchaseId, 'secret' => $secret, 'children' => $children, 'email' => $email, 'settledAt' => null];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The purchase kept for a session.
     *
     * @param  string  $sessionId  The session.
     * @return ?array{purchaseId: string, secret: string, children: int, email: ?string, settledAt: ?int} Null where this browser holds none for it.
     */
    public function find(string $sessionId): ?array
    {
        return $this->all()[$sessionId] ?? null;
    }

    /**
     * The secret of a purchase kept for a session, where the id is the one kept.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $purchaseId  The purchase, as an address names it.
     * @return ?string Null where this browser holds no such purchase for the session.
     */
    public function secretOf(string $sessionId, string $purchaseId): ?string
    {
        $kept = $this->find($sessionId);

        return $kept !== null && hash_equals($kept['purchaseId'], $purchaseId) ? $kept['secret'] : null;
    }

    /**
     * Whether the purchase kept for a session, completed or paid and not given, is still drawn as that: the
     * first such draw is noted, and it is drawn so until {@see SETTLED_SECONDS} after it. Where that time is
     * past it is forgotten, and false.
     *
     * @param  string  $sessionId  The session.
     * @param  int  $now  Now, in seconds since the epoch.
     */
    public function stillShown(string $sessionId, int $now): bool
    {
        $kept = $this->all();
        if (! isset($kept[$sessionId])) {
            return false;
        }
        $first = $kept[$sessionId]['settledAt'];
        if ($first === null) {
            $kept[$sessionId]['settledAt'] = $now;
            $this->session->put(self::SESSION, $kept);

            return true;
        }
        if ($now - $first < self::SETTLED_SECONDS) {
            return true;
        }
        $this->forget($sessionId);

        return false;
    }

    /**
     * Forget the purchase kept for a session, and the checkouts that go back to the session's page.
     *
     * @param  string  $sessionId  The session.
     */
    public function forget(string $sessionId): void
    {
        $kept = $this->all();
        unset($kept[$sessionId]);
        $this->session->put(self::SESSION, $kept);
        $this->checkouts->forgetBackTo($this->urls->route('sessions.show', ['sessionId' => $sessionId], false));
    }

    /**
     * Every purchase kept, by session; what is not of the form kept is left out.
     *
     * @return array<string, array{purchaseId: string, secret: string, children: int, email: ?string, settledAt: ?int}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $sessionId => $entry) {
            if (is_string($sessionId) && is_array($entry) && is_string($entry['purchaseId'] ?? null) && is_string($entry['secret'] ?? null) && is_int($entry['children'] ?? null)) {
                $email = $entry['email'] ?? null;
                $settledAt = $entry['settledAt'] ?? null;
                $kept[$sessionId] = ['purchaseId' => $entry['purchaseId'], 'secret' => $entry['secret'], 'children' => $entry['children'], 'email' => is_string($email) && $email !== '' ? $email : null, 'settledAt' => is_int($settledAt) ? $settledAt : null];
            }
        }

        return $kept;
    }
}
