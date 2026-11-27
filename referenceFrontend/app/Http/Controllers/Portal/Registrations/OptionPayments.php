<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use Illuminate\Contracts\Session\Session;

/**
 * The purchases of a dearer option an admin or an instructor opened in this browser (docs/design.md EVT-44),
 * each with its secret, kept in the session so the page that shows the code to scan can draw the address of
 * the page that pays it ({@see ShowOptionPaymentCode}), and never in an address of this browser's own.
 */
final readonly class OptionPayments
{
    /** The session key the secrets are kept under, by the purchase's id. */
    private const string KEY = 'optionPayments';

    /** The most kept at once; the oldest goes first. */
    private const int MOST = 20;

    /**
     * @param  Session  $session  The session.
     */
    public function __construct(private Session $session) {}

    /**
     * Keep a purchase's secret.
     *
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     */
    public function keep(string $purchaseId, #[\SensitiveParameter] string $secret): void
    {
        $kept = $this->all();
        unset($kept[$purchaseId]);
        $kept[$purchaseId] = $secret;
        $this->session->put(self::KEY, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * A purchase's secret; null where this browser keeps none for it.
     *
     * @param  string  $purchaseId  The purchase.
     */
    public function secretOf(string $purchaseId): ?string
    {
        return $this->all()[$purchaseId] ?? null;
    }

    /**
     * Every secret kept, by purchase; what is not of the form kept is left out.
     *
     * @return array<string, string>
     */
    private function all(): array
    {
        $kept = $this->session->get(self::KEY);

        return is_array($kept) ? array_filter($kept, static fn (mixed $secret, mixed $id): bool => is_string($secret) && is_string($id), ARRAY_FILTER_USE_BOTH) : [];
    }
}
