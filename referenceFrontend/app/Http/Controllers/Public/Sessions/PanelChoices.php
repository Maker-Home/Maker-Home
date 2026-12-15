<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use Illuminate\Contracts\Session\Session;

/**
 * What the person signed in chose on the member's side of a session's panel before registering
 * (docs/design.md PAY-17, PAY-18): the discount code applied and the donation chosen, by the session, kept in
 * the session store on the frontend's own server, as a session walk-in code is ({@see WalkInCodes}). It
 * decides nothing about either: whether a code takes anything off and what a donation costs are the
 * server's, quoted each time the side is drawn. Both are forgotten when a registration goes through, and
 * when the side is drawn with neither offered; a code on Remove and a donation on "No donation". They are
 * the person's own: a sign-in forgets them, and a page served while they are kept is kept by no shared cache
 * (App\Services\SignIn\SessionSignInStore, App\Http\Middleware\MarkCacheControl). The oldest session goes first
 * where a browser keeps more than a few.
 */
final readonly class PanelChoices
{
    /** The session key the choices are kept under, by their session's id. */
    public const string SESSION = 'events.panelChoices';

    /** The most sessions one browser keeps choices for at once; the oldest goes first. */
    public const int MOST = 3;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(
        private Session $session,
    ) {}

    /**
     * The discount code applied on the panel of a session; null where none is.
     *
     * @param  string  $sessionId  The session.
     */
    public function code(string $sessionId): ?string
    {
        return $this->all()[$sessionId]['code'] ?? null;
    }

    /**
     * The donation chosen on the panel of a session: the price's id and, for "Other amount", the amount
     * in minor units and its currency; null where none is.
     *
     * @param  string  $sessionId  The session.
     * @return ?array{priceId: string, amount: ?int, currency: ?string}
     */
    public function donation(string $sessionId): ?array
    {
        return $this->all()[$sessionId]['donation'] ?? null;
    }

    /**
     * Keep the code applied for a session, in place of one kept before.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $code  The code, as the server took it.
     */
    public function keepCode(string $sessionId, string $code): void
    {
        $this->put($sessionId, $code, $this->donation($sessionId));
    }

    /**
     * Keep the donation chosen for a session, in place of one kept before.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $priceId  The donation item's price.
     * @param  ?int  $amount  The amount chosen, in minor units, for a price with no amount of its own; null otherwise.
     * @param  ?string  $currency  The amount's currency; null where no amount is chosen.
     */
    public function keepDonation(string $sessionId, string $priceId, ?int $amount, ?string $currency): void
    {
        $this->put($sessionId, $this->code($sessionId), ['priceId' => $priceId, 'amount' => $amount, 'currency' => $amount === null ? null : $currency]);
    }

    /**
     * Forget the code applied for a session.
     *
     * @param  string  $sessionId  The session.
     */
    public function forgetCode(string $sessionId): void
    {
        $this->put($sessionId, null, $this->donation($sessionId));
    }

    /**
     * Forget the donation chosen for a session.
     *
     * @param  string  $sessionId  The session.
     */
    public function forgetDonation(string $sessionId): void
    {
        $this->put($sessionId, $this->code($sessionId), null);
    }

    /**
     * Forget both choices for a session, as when a registration goes through.
     *
     * @param  string  $sessionId  The session.
     */
    public function forget(string $sessionId): void
    {
        $this->put($sessionId, null, null);
    }

    /**
     * Keep the choices for a session, and drop the session where neither is left.
     *
     * @param  string  $sessionId  The session.
     * @param  ?string  $code  The code applied; null for none.
     * @param  ?array{priceId: string, amount: ?int, currency: ?string}  $donation  The donation chosen; null for none.
     */
    private function put(string $sessionId, ?string $code, ?array $donation): void
    {
        $kept = $this->all();
        $had = isset($kept[$sessionId]);
        unset($kept[$sessionId]);
        if ($code === null && $donation === null) {
            if ($had) {
                $this->session->put(self::SESSION, $kept);
            }

            return;
        }
        $kept[$sessionId] = ['code' => $code, 'donation' => $donation];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * Every choice kept, by session; what is not of the form kept is left out.
     *
     * @return array<string, array{code: ?string, donation: ?array{priceId: string, amount: ?int, currency: ?string}}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $kept = [];
        foreach (is_array($stored) ? $stored : [] as $sessionId => $entry) {
            if (! is_string($sessionId) || ! is_array($entry)) {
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
                $kept[$sessionId] = ['code' => $code, 'donation' => $donation];
            }
        }

        return $kept;
    }
}
