<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\WalkInCodeInput;
use Illuminate\Contracts\Session\Session;

/**
 * The event walk-in codes this browser was let in with (docs/design.md EVT-40, SEC-19): the code's id and
 * its secret, by the event, kept in the session store on the frontend's own server and encrypted, as a held
 * purchase is ({@see HeldPurchases}). The browser never holds the secret after the landing. A code is kept
 * across a sign-in, since a member scans it and then signs in to register; signing out forgets it with the
 * rest of the session. It is forgotten once the person holds a registration of the event, once the server
 * refuses it, and once its read says it is no longer open or paying. The oldest goes first where a browser
 * keeps more than a few.
 */
final readonly class WalkInCodes
{
    /** The session key the codes are kept under, by their event's id. */
    public const string SESSION = 'events.walkInCodes';

    /** The most codes one browser keeps at once; the oldest goes first. */
    public const int MOST = 3;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep the code just read for its event, in place of one kept before for it.
     *
     * @param  string  $eventId  The event.
     * @param  string  $codeId  The code's id.
     * @param  string  $secret  The code's secret, from the address the card drew.
     */
    public function keep(string $eventId, string $codeId, #[\SensitiveParameter] string $secret): void
    {
        $kept = $this->all();
        unset($kept[$eventId]);
        $kept[$eventId] = ['id' => $codeId, 'secret' => $secret];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The code kept for an event, as a call that registers carries it.
     *
     * @param  string  $eventId  The event.
     * @return ?WalkInCodeInput Null where this browser keeps none for it.
     */
    public function find(string $eventId): ?WalkInCodeInput
    {
        $kept = $this->all()[$eventId] ?? null;

        return $kept === null ? null : new WalkInCodeInput($kept['id'], $kept['secret']);
    }

    /**
     * The code kept for an event as a call's field: left out where none is kept.
     *
     * @param  string  $eventId  The event.
     */
    public function input(string $eventId): WalkInCodeInput|Omitted
    {
        return $this->find($eventId) ?? Omitted::Field;
    }

    /**
     * Forget the code kept for an event where the server refused it.
     *
     * @param  string  $eventId  The event.
     * @param  Refusal  $refusal  The server's refusal of a call that carried it.
     */
    public function forgetWhereRefused(string $eventId, Refusal $refusal): void
    {
        if ($refusal->error->code === RefusalCode::WalkInCodeRefused->value) {
            $this->forget($eventId);
        }
    }

    /**
     * Forget the code kept for an event.
     *
     * @param  string  $eventId  The event.
     */
    public function forget(string $eventId): void
    {
        $kept = $this->all();
        if (! isset($kept[$eventId])) {
            return;
        }
        unset($kept[$eventId]);
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * Every code kept, by event; what is not of the form kept is left out.
     *
     * @return array<string, array{id: string, secret: string}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $eventId => $entry) {
            if (is_string($eventId) && is_array($entry) && is_string($entry['id'] ?? null) && is_string($entry['secret'] ?? null)) {
                $kept[$eventId] = ['id' => $entry['id'], 'secret' => $entry['secret']];
            }
        }

        return $kept;
    }
}
