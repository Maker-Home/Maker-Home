<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use Illuminate\Contracts\Session\Session;

/**
 * What the person signed in chose on the member's side of an event's panel before registering
 * (docs/design.md PAY-17, PAY-18): the discount code applied and the donation chosen, by the event, kept in
 * the session store on the frontend's own server, as an event walk-in code is ({@see WalkInCodes}). It
 * decides nothing about either: whether a code takes anything off and what a donation costs are the
 * server's, quoted each time the side is drawn. Both are forgotten when a registration goes through, and
 * when the side is drawn with neither offered; a code on Remove and a donation on "No donation". They are
 * the person's own: a sign-in forgets them, and a page served while they are kept is kept by no shared cache
 * (App\Services\SignIn\SessionSignInStore, App\Http\Middleware\MarkCacheControl). The oldest event goes first
 * where a browser keeps more than a few.
 */
final readonly class PanelChoices
{
    /** The session key the choices are kept under, by their event's id. */
    public const string SESSION = 'events.panelChoices';

    /** The most events one browser keeps choices for at once; the oldest goes first. */
    public const int MOST = 3;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(
        private Session $session,
    ) {}

    /**
     * The discount code applied on the panel of an event; null where none is.
     *
     * @param  string  $eventId  The event.
     */
    public function code(string $eventId): ?string
    {
        return $this->all()[$eventId]['code'] ?? null;
    }

    /**
     * The donation chosen on the panel of an event: the price's id and, for "Other amount", the amount
     * in minor units and its currency; null where none is.
     *
     * @param  string  $eventId  The event.
     * @return ?array{priceId: string, amount: ?int, currency: ?string}
     */
    public function donation(string $eventId): ?array
    {
        return $this->all()[$eventId]['donation'] ?? null;
    }

    /**
     * Keep the code applied for an event, in place of one kept before.
     *
     * @param  string  $eventId  The event.
     * @param  string  $code  The code, as the server took it.
     */
    public function keepCode(string $eventId, string $code): void
    {
        $this->put($eventId, $code, $this->donation($eventId));
    }

    /**
     * Keep the donation chosen for an event, in place of one kept before.
     *
     * @param  string  $eventId  The event.
     * @param  string  $priceId  The donation item's price.
     * @param  ?int  $amount  The amount chosen, in minor units, for a price with no amount of its own; null otherwise.
     * @param  ?string  $currency  The amount's currency; null where no amount is chosen.
     */
    public function keepDonation(string $eventId, string $priceId, ?int $amount, ?string $currency): void
    {
        $this->put($eventId, $this->code($eventId), ['priceId' => $priceId, 'amount' => $amount, 'currency' => $amount === null ? null : $currency]);
    }

    /**
     * Forget the code applied for an event.
     *
     * @param  string  $eventId  The event.
     */
    public function forgetCode(string $eventId): void
    {
        $this->put($eventId, null, $this->donation($eventId));
    }

    /**
     * Forget the donation chosen for an event.
     *
     * @param  string  $eventId  The event.
     */
    public function forgetDonation(string $eventId): void
    {
        $this->put($eventId, $this->code($eventId), null);
    }

    /**
     * Forget both choices for an event, as when a registration goes through.
     *
     * @param  string  $eventId  The event.
     */
    public function forget(string $eventId): void
    {
        $this->put($eventId, null, null);
    }

    /**
     * Keep the choices for an event, and drop the event where neither is left.
     *
     * @param  string  $eventId  The event.
     * @param  ?string  $code  The code applied; null for none.
     * @param  ?array{priceId: string, amount: ?int, currency: ?string}  $donation  The donation chosen; null for none.
     */
    private function put(string $eventId, ?string $code, ?array $donation): void
    {
        $kept = $this->all();
        $had = isset($kept[$eventId]);
        unset($kept[$eventId]);
        if ($code === null && $donation === null) {
            if ($had) {
                $this->session->put(self::SESSION, $kept);
            }

            return;
        }
        $kept[$eventId] = ['code' => $code, 'donation' => $donation];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * Every choice kept, by event; what is not of the form kept is left out.
     *
     * @return array<string, array{code: ?string, donation: ?array{priceId: string, amount: ?int, currency: ?string}}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $eventId => $entry) {
            if (! is_string($eventId) || ! is_array($entry)) {
                continue;
            }
            $code = is_string($entry['code'] ?? null) ? $entry['code'] : null;
            $donation = $entry['donation'] ?? null;
            $donation = is_array($donation) && is_string($donation['priceId'] ?? null) ? [
                'priceId' => $donation['priceId'],
                'amount' => is_int($donation['amount'] ?? null) ? $donation['amount'] : null,
                'currency' => is_string($donation['currency'] ?? null) ? $donation['currency'] : null,
            ] : null;
            if ($code !== null || $donation !== null) {
                $kept[$eventId] = ['code' => $code, 'donation' => $donation];
            }
        }

        return $kept;
    }
}
