<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Services\Checkout\CheckoutSessions;
use Illuminate\Contracts\Session\Session;

/**
 * The purchases this browser's session started, kept in the session store on the frontend's own server
 * and encrypted (docs/design.md SEC-19), as the checkouts are ({@see CheckoutSessions}).
 * A purchase is found here by its id and by nothing else: one another browser started is not here, so no
 * page of this frontend reaches it, whatever id the address names. The browser never holds its secret.
 */
final readonly class PurchaseSessions
{
    /** The session key the purchases are kept under. */
    public const string SESSION = 'purchase.kept';

    /** The most purchases one browser keeps at once; the oldest goes first. */
    public const int MOST = 10;

    /**
     * @param  Session  $session  The session store.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a purchase, in place of the one of the same id.
     *
     * @param  KeptPurchase  $purchase  The purchase.
     */
    public function keep(KeptPurchase $purchase): void
    {
        $kept = $this->stored();
        unset($kept[$purchase->id]);
        $kept[$purchase->id] = $purchase->toArray();
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The purchase of that id, where this session started it.
     *
     * @param  string  $purchaseId  The purchase's id, as an address names it.
     * @return ?KeptPurchase Null where this session did not start it.
     */
    public function find(string $purchaseId): ?KeptPurchase
    {
        $kept = $this->stored()[$purchaseId] ?? null;

        return is_array($kept) ? KeptPurchase::fromArray($kept) : null;
    }

    /**
     * What the session holds, by purchase id.
     *
     * @return array<array-key, mixed>
     */
    private function stored(): array
    {
        $stored = $this->session->get(self::SESSION);

        return is_array($stored) ? $stored : [];
    }
}
