<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use Illuminate\Contracts\Session\Session;

/**
 * The seats this browser holds at an event, for the nonmember's side of its panel (docs/design.md EVT-4,
 * EVT-6): the purchase that pressing "Continue" started, by its event, with the purchase's secret and how many children it registers, kept
 * in the session store on the frontend's own server and encrypted, as a checkout's is (SEC-19). The
 * browser never holds the secret, and nothing the person typed is kept here: the purchase's own read says
 * how it stands. A purchase is forgotten once it is completed, canceled or run out, and the oldest goes
 * first where a browser holds more than a few.
 */
final readonly class HeldPurchases
{
    /** The session key the purchases are kept under, by their event's id. */
    public const string SESSION = 'events.purchases';

    /** The most purchases one browser keeps at once; the oldest goes first. */
    public const int MOST = 5;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep the purchase just started for an event, in place of one kept before for it.
     *
     * @param  string  $eventId  The event.
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  The purchase's secret, shown once when it was started.
     * @param  int  $children  How many children it registers, so the step can say whom each agreement is
     *                         for without keeping a name.
     */
    public function keep(string $eventId, string $purchaseId, #[\SensitiveParameter] string $secret, int $children): void
    {
        $kept = $this->all();
        unset($kept[$eventId]);
        $kept[$eventId] = ['purchaseId' => $purchaseId, 'secret' => $secret, 'children' => $children];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The purchase kept for an event.
     *
     * @param  string  $eventId  The event.
     * @return ?array{purchaseId: string, secret: string, children: int} Null where this browser holds none for it.
     */
    public function find(string $eventId): ?array
    {
        return $this->all()[$eventId] ?? null;
    }

    /**
     * The secret of a purchase kept for an event, where the id is the one kept.
     *
     * @param  string  $eventId  The event.
     * @param  string  $purchaseId  The purchase, as an address names it.
     * @return ?string Null where this browser holds no such purchase for the event.
     */
    public function secretOf(string $eventId, string $purchaseId): ?string
    {
        $kept = $this->find($eventId);

        return $kept !== null && hash_equals($kept['purchaseId'], $purchaseId) ? $kept['secret'] : null;
    }

    /**
     * Forget the purchase kept for an event.
     *
     * @param  string  $eventId  The event.
     */
    public function forget(string $eventId): void
    {
        $kept = $this->all();
        unset($kept[$eventId]);
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * Every purchase kept, by event; what is not of the form kept is left out.
     *
     * @return array<string, array{purchaseId: string, secret: string, children: int}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $eventId => $entry) {
            if (is_string($eventId) && is_array($entry) && is_string($entry['purchaseId'] ?? null) && is_string($entry['secret'] ?? null) && is_int($entry['children'] ?? null)) {
                $kept[$eventId] = ['purchaseId' => $entry['purchaseId'], 'secret' => $entry['secret'], 'children' => $entry['children']];
            }
        }

        return $kept;
    }
}
