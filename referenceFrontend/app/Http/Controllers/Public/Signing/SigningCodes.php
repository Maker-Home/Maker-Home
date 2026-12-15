<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\Http\Controllers\Public\Sessions\WalkInCodes;
use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;

/**
 * The signature request codes this browser landed with (docs/design.md AGR-6, SEC-19): each request's id,
 * the code's secret and when the request runs out, by the request, kept in the session store on the
 * frontend's own server and encrypted, as a session walk-in code is ({@see WalkInCodes}).
 * The browser never holds the secret after the landing. A code is kept until the moment its request runs
 * out, and any read of the keeper past that moment drops it. It is forgotten once the agreement is signed
 * with it, and once the server refuses it. The oldest goes first where a browser keeps more than a few.
 */
final readonly class SigningCodes
{
    /** The session key the codes are kept under, by their request's id. */
    public const string SESSION = 'signing.codes';

    /** The most codes one browser keeps at once; the oldest goes first. */
    public const int MOST = 3;

    /**
     * @param  Session  $session  The session store.
     * @param  ClockInterface  $clock  Now, against when each request runs out.
     */
    public function __construct(
        private Session $session,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep the code just read for its request, in place of one kept before for it.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @param  string  $secret  The code's secret, from the address the card drew.
     * @param  \DateTimeImmutable  $expiresAt  When the request runs out, as its read says.
     */
    public function keep(string $signatureRequestId, #[\SensitiveParameter] string $secret, \DateTimeImmutable $expiresAt): void
    {
        $kept = $this->all();
        unset($kept[$signatureRequestId]);
        $kept[$signatureRequestId] = ['secret' => $secret, 'expiresAt' => $expiresAt->getTimestamp()];
        $this->session->put(self::SESSION, array_slice($kept, -self::MOST, null, true));
    }

    /**
     * The secret kept for a request.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?string Null where this browser keeps none for it, or the request has run out.
     */
    public function secretFor(string $signatureRequestId): ?string
    {
        return $this->all()[$signatureRequestId]['secret'] ?? null;
    }

    /**
     * Forget the code kept for a request.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    public function forget(string $signatureRequestId): void
    {
        $kept = $this->all();
        if (! isset($kept[$signatureRequestId])) {
            return;
        }
        unset($kept[$signatureRequestId]);
        $this->session->put(self::SESSION, $kept);
    }

    /**
     * Every code kept, by request, that has not run out; what is not of the form kept is left out, and a
     * code past the moment its request runs out is dropped from the session.
     *
     * @return array<string, array{secret: string, expiresAt: int}>
     */
    private function all(): array
    {
        $stored = $this->session->get(self::SESSION);
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        $dropped = false;
        foreach (is_array($stored) ? $stored : [] as $signatureRequestId => $entry) {
            if (! is_string($signatureRequestId) || ! is_array($entry) || ! is_string($entry['secret'] ?? null) || ! is_int($entry['expiresAt'] ?? null) || $entry['expiresAt'] <= $now) {
                $dropped = true;

                continue;
            }
            $kept[$signatureRequestId] = ['secret' => $entry['secret'], 'expiresAt' => $entry['expiresAt']];
        }
        if ($dropped) {
            $this->session->put(self::SESSION, $kept);
        }

        return $kept;
    }
}
