<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use Illuminate\Contracts\Session\Session;

/**
 * The checkouts this browser's session started, kept in the session store on the frontend's own server
 * and encrypted (decisions 23 and 58 of the phase 2 plan, docs/design.md SEC-19). A checkout is found
 * here by its id, or by the value that names it on the way back from a payment company's own page, and by
 * nothing else: a checkout another browser started is not here, so no page and no route of the checkout
 * reaches it, whatever id the address names. The browser never holds a checkout's secret.
 */
final readonly class CheckoutSessions
{
    /** The session key the checkouts are kept under. */
    public const string SESSION = 'checkout.kept';

    /** The most checkouts one browser keeps at once; the oldest goes first. */
    public const int MOST = 10;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a checkout, in place of the one of the same id.
     *
     * @param  KeptCheckout  $checkout  The checkout.
     */
    public function keep(KeptCheckout $checkout): void
    {
        $kept = $this->stored();
        unset($kept[$checkout->id]);
        $kept[$checkout->id] = $checkout->toArray();
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The checkout of that id, where this session started it.
     *
     * @param  string  $checkoutId  The checkout's id, as an address names it.
     * @return ?KeptCheckout Null where this session did not start it.
     */
    public function find(string $checkoutId): ?KeptCheckout
    {
        $kept = $this->stored()[$checkoutId] ?? null;

        return is_array($kept) ? KeptCheckout::fromArray($kept) : null;
    }

    /**
     * The checkout a payment company's page sends the person back with.
     *
     * @param  string  $returnState  The value the address came back with.
     * @return ?KeptCheckout Null where no checkout of this session carries it.
     */
    public function findByReturnState(string $returnState): ?KeptCheckout
    {
        if ($returnState === '') {
            return null;
        }
        foreach ($this->stored() as $kept) {
            $checkout = is_array($kept) ? KeptCheckout::fromArray($kept) : null;
            if ($checkout !== null && $checkout->returnState !== null && hash_equals($checkout->returnState, $returnState)) {
                return $checkout;
            }
        }

        return null;
    }

    /**
     * Forget a checkout, once it is done.
     *
     * @param  string  $checkoutId  The checkout's id.
     */
    public function forget(string $checkoutId): void
    {
        $kept = $this->stored();
        unset($kept[$checkoutId]);
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * Forget every checkout that goes back to a page once it is done, as the purchase of that page is
     * forgotten.
     *
     * @param  string  $backTo  The page's path.
     */
    public function forgetBackTo(string $backTo): void
    {
        $kept = [];
        foreach ($this->stored() as $id => $stored) {
            $checkout = is_array($stored) ? KeptCheckout::fromArray($stored) : null;
            if ($checkout === null || $checkout->backTo !== $backTo) {
                $kept[$id] = $stored;
            }
        }
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * What the session holds, by checkout id.
     *
     * @return array<array-key, mixed>
     */
    private function stored(): array
    {
        $stored = $this->session->get(self::SESSION);

        return is_array($stored) ? $stored : [];
    }
}
