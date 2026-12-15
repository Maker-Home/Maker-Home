<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

/**
 * What a charge the panel waits on came to ({@see ChargeWait}): taken, not taken with what the person is
 * told, still being settled, or no longer one the server gives.
 */
final readonly class ChargeOutcome
{
    /** The money was taken. */
    public const string TAKEN_STATE = 'taken';

    /** Nothing was taken. */
    public const string NOT_TAKEN_STATE = 'notTaken';

    /** The charge is not settled yet. */
    public const string WAITING_STATE = 'waiting';

    /** The server no longer gives the charge. */
    public const string GONE_STATE = 'gone';

    /** What the person is told where nothing was taken and the server gives no reason to say more. */
    public const string NOT_TAKEN = 'Your card was not charged, so you are not registered. Try again.';

    /** What the person is told where the charge may work later. */
    public const string TRY_LATER = 'Your card was not charged, so you are not registered. Try again in a little while.';

    /** What the person is told where the card will not work. */
    public const string DECLINED = 'Your card was declined, so you are not registered. Paying with another card is not offered here yet.';

    /** What the person is told where their bank asks something of them first. */
    public const string ASK_THE_BANK = 'Your card was not charged, so you are not registered. Your bank may want you to confirm the payment, or the card may have expired. Check with your bank, then try again.';

    /** What the panel says while the charge is still being settled. */
    public const string WAITING = 'Your payment is taking longer than usual. You do not need to pay again. This page checks again by itself.';

    /**
     * @param  string  $state  One of the states above.
     * @param  ?string  $words  What the person is told where nothing was taken; null otherwise.
     * @param  ?string  $chargeId  The charge still being settled; null otherwise.
     */
    private function __construct(
        public string $state,
        public ?string $words,
        public ?string $chargeId,
    ) {}

    /**
     * The money was taken.
     */
    public static function taken(): self
    {
        return new self(self::TAKEN_STATE, null, null);
    }

    /**
     * Nothing was taken.
     *
     * @param  string  $words  What the person is told.
     */
    public static function notTaken(string $words): self
    {
        return new self(self::NOT_TAKEN_STATE, $words, null);
    }

    /**
     * The charge is not settled yet.
     *
     * @param  string  $chargeId  The charge.
     */
    public static function waitingOn(string $chargeId): self
    {
        return new self(self::WAITING_STATE, null, $chargeId);
    }

    /**
     * The server no longer gives the charge.
     */
    public static function gone(): self
    {
        return new self(self::GONE_STATE, null, null);
    }

    /**
     * Whether the charge is still being settled.
     */
    public function waiting(): bool
    {
        return $this->state === self::WAITING_STATE;
    }
}
