<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\Money;
use App\ApiClient\MoneyInput;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\WalkInCode;
use App\ApiClient\WalkInCodeInput;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;

/**
 * The session walk-in codes this browser was let in with (docs/design.md EVT-40, SEC-19): the code's id, its
 * secret and when it runs out, by the session, kept in the session store on the frontend's own server and
 * encrypted, as a held purchase is ({@see HeldPurchases}). The browser never holds the secret after the
 * landing. A code is kept across a sign-in, since a member scans it and then signs in to register; signing
 * out forgets it with the rest of the session. A code no press has gone through with is kept until the
 * moment it runs out, and any read of the keeper past that moment drops it. Once a press with it has gone
 * through, a registration made or a purchase opened ({@see self::pressed()}), time no longer drops it, so
 * a person who pays or comes back after its minutes is still shown that they are on the roster. Either is
 * forgotten once the person's page has said they are on the roster, once the server refuses it, and once
 * its read says it is not there or not this person's. The oldest goes first where a browser keeps more
 * than a few.
 */
final readonly class WalkInCodes
{
    /** The session key the codes are kept under, by their session's id. */
    public const string SESSION = 'events.walkInCodes';

    /** The most codes one browser keeps at once; the oldest goes first. */
    public const int MOST = 3;

    /**
     * @param  Session  $sessionStore  The session store.
     * @param  ClockInterface  $clock  Now, against when each code runs out.
     */
    public function __construct(
        private Session $sessionStore,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep the code just read for its session, in place of one kept before for it.
     *
     * @param  string  $sessionId  The session.
     * @param  string  $codeId  The code's id.
     * @param  string  $secret  The code's secret, from the address the card drew.
     * @param  \DateTimeImmutable  $expiresAt  When the code runs out, as its read says.
     */
    public function keep(string $sessionId, string $codeId, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt): void
    {
        $kept = $this->all();
        unset($kept[$sessionId]);
        $kept[$sessionId] = ['id' => $codeId, 'secret' => $secret, 'expiresAt' => $expiresAt->getTimestamp(), 'pressed' => false];
        $this->sessionStore->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * Mark the code kept for a session as one a press has gone through with, a registration made or a
     * purchase opened: time no longer drops it.
     *
     * @param  string  $sessionId  The session.
     */
    public function pressed(string $sessionId): void
    {
        $kept = $this->all();
        if (! isset($kept[$sessionId])) {
            return;
        }
        $kept[$sessionId]['pressed'] = true;
        $this->sessionStore->put(self::SESSION, $kept);
    }

    /**
     * The code kept for a session, as a call that registers carries it.
     *
     * @param  string  $sessionId  The session.
     * @return ?WalkInCodeInput Null where this browser keeps none for it.
     */
    public function find(string $sessionId): ?WalkInCodeInput
    {
        $kept = $this->all()[$sessionId] ?? null;

        return $kept === null ? null : new WalkInCodeInput($kept['id'], $kept['secret']);
    }

    /**
     * Forget the code kept for a session where the server refused it.
     *
     * @param  string  $sessionId  The session.
     * @param  Refusal  $refusal  The server's refusal of a call that carried it.
     */
    public function forgetWhereRefused(string $sessionId, Refusal $refusal): void
    {
        if ($refusal->error->code === RefusalCode::WalkInCodeRefused->value) {
            $this->forget($sessionId);
        }
    }

    /**
     * Forget the code kept for a session.
     *
     * @param  string  $sessionId  The session.
     */
    public function forget(string $sessionId): void
    {
        $kept = $this->all();
        if (! isset($kept[$sessionId])) {
            return;
        }
        unset($kept[$sessionId]);
        $this->sessionStore->put(self::SESSION, $kept);
    }

    /**
     * What registering with a code costs the person, from the code's own read: its `price`, the seat and the
     * materials fee together as the server bills them, 0 where they cost nothing. Null where the read gives
     * no session, and where it gives no price while the session's seat or its materials fee has one, as where
     * the server could not price it now: no amount is then shown and nothing is called free, and the person
     * pays at the checkout, which shows its own total. A read that gives no price for a session that states
     * none is nothing to pay, an amount of 0 in no currency.
     *
     * @param  WalkInCode  $code  The code, as its read answered it with its secret.
     */
    public static function amount(WalkInCode $code): ?Money
    {
        if ($code->session === null) {
            return null;
        }
        if ($code->price !== null) {
            return $code->price;
        }
        $priced = [];
        foreach ($code->session->pricingLevels ?? [] as $level) {
            array_push($priced, ...array_filter([$level->memberPrice, $level->nonmemberPrice, $level->materialsFee], static fn (?Money $price): bool => $price !== null && $price->amount > 0));
        }

        return $priced === [] ? new Money(0, '') : null;
    }

    /**
     * What registering with a code charges the person's card, from the code's own read: its `amountDue`, the
     * price less the person's credit that comes off (docs/design.md PAY-32), where the read gives a price;
     * otherwise as {@see amount()} answers it.
     *
     * @param  WalkInCode  $code  The code, as its read answered it with its secret.
     */
    public static function due(WalkInCode $code): ?Money
    {
        return $code->price !== null && $code->amountDue !== null ? $code->amountDue : self::amount($code);
    }

    /**
     * The amount drawn as the server takes it back, `expectedTotal` of a registration with the code; null
     * for an amount in no currency, which no read of the server gave and so is not sent.
     *
     * @param  Money  $amount  The amount drawn.
     */
    public static function expected(Money $amount): ?MoneyInput
    {
        return AmountShown::expected($amount);
    }

    /**
     * An amount as the form of the page that drew it carries it back: "3500 USD", or "0" for nothing to pay.
     *
     * @param  Money  $amount  The amount drawn.
     */
    public static function shownAs(Money $amount): string
    {
        return AmountShown::field($amount);
    }

    /**
     * Every code kept, by session, that has not run out or that a press has gone through with; what is not of
     * the form kept is left out, and a code no press has gone through with past the moment it runs out is
     * dropped from the session.
     *
     * @return array<string, array{id: string, secret: string, expiresAt: int, pressed: bool}>
     */
    private function all(): array
    {
        $stored = $this->sessionStore->get(self::SESSION);
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        $dropped = false;
        foreach (is_array($stored) ? $stored : [] as $sessionId => $entry) {
            if (! is_string($sessionId) || ! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['secret'] ?? null) || ! is_int($entry['expiresAt'] ?? null)) {
                $dropped = true;

                continue;
            }
            $pressed = ($entry['pressed'] ?? false) === true;
            if (! $pressed && $entry['expiresAt'] <= $now) {
                $dropped = true;

                continue;
            }
            $kept[$sessionId] = ['id' => $entry['id'], 'secret' => $entry['secret'], 'expiresAt' => $entry['expiresAt'], 'pressed' => $pressed];
        }
        if ($dropped) {
            $this->sessionStore->put(self::SESSION, $kept);
        }

        return $kept;
    }
}
