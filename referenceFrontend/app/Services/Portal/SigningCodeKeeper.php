<?php

declare(strict_types=1);

namespace App\Services\Portal;

use Illuminate\Contracts\Session\Session;
use Psr\Clock\ClockInterface;

/**
 * The keeper of the codes to sign an agreement that this browser made and shows (docs/design.md AGR-6,
 * MEM-22): the roster's, by class, and onboarding's, by person, each under a session key of its own.
 *
 * A code's secret, which the server gives once, is kept in the session store on the frontend's own server,
 * encrypted, and nowhere else: never in an address, a link, a field or the log. It is kept with the moment
 * the code runs out beside it, and any read past that moment drops it. Beside it are the request's id,
 * what it was made about (the check-in it waits on, or the agreement it asks) and the name it is for,
 * which are no credential. A session keeps a few codes in each store at once, and the oldest goes first.
 */
final readonly class SigningCodeKeeper
{
    /** The most codes one session keeps in one store at once; the oldest goes first. */
    private const int MOST_KEPT = 3;

    /**
     * @param  Session  $session  Where the codes are kept.
     * @param  ClockInterface  $clock  Now, against when each code runs out.
     */
    public function __construct(
        private Session $session,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep a code just made, in place of one kept before by the same id, last, keeping at most a few.
     *
     * @param  string  $store  The session key of the store.
     * @param  string  $by  What the code is kept by: the class or the person.
     * @param  array{id: string, about: string, name: string, secret: string, expiresAt: int}  $entry  The request, what it is about, the name it is for, its secret and when it runs out.
     */
    public function keep(string $store, string $by, #[\SensitiveParameter] array $entry): void
    {
        $kept = $this->kept($store);
        unset($kept[$by]);
        $kept[$by] = $entry;
        $this->session->put($store, array_slice($kept, -self::MOST_KEPT, null, true));
    }

    /**
     * Forget the code kept by an id.
     *
     * @param  string  $store  The session key of the store.
     * @param  string  $by  What the code is kept by.
     */
    public function forget(string $store, string $by): void
    {
        $kept = $this->kept($store);
        if (! isset($kept[$by])) {
            return;
        }
        unset($kept[$by]);
        if ($kept === []) {
            $this->session->forget($store);

            return;
        }
        $this->session->put($store, $kept);
    }

    /**
     * Every code kept in a store, by what it is kept by; what is not of the form kept is left out. A
     * secret kept past the moment its code runs out, or kept with no such moment, is dropped from the
     * session, and the rest kept.
     *
     * @param  string  $store  The session key of the store.
     * @return array<string, array{id: string, about: string, name: string, secret: ?string, expiresAt: ?int}>
     */
    public function kept(string $store): array
    {
        $stored = $this->session->get($store);
        $now = $this->clock->now()->getTimestamp();
        $kept = [];
        $changed = false;
        foreach (is_array($stored) ? $stored : [] as $by => $entry) {
            if (! is_string($by) || ! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['about'] ?? null)) {
                $changed = true;

                continue;
            }
            $secret = is_string($entry['secret'] ?? null) ? $entry['secret'] : null;
            $expiresAt = is_int($entry['expiresAt'] ?? null) ? $entry['expiresAt'] : null;
            if ($secret !== null && ($expiresAt === null || $expiresAt <= $now)) {
                $secret = null;
                $changed = true;
            }
            $kept[$by] = [
                'id' => $entry['id'], 'about' => $entry['about'], 'name' => is_string($entry['name'] ?? null) ? $entry['name'] : '',
                'secret' => $secret, 'expiresAt' => $secret === null ? null : $expiresAt,
            ];
        }
        if ($changed) {
            $this->session->put($store, $kept);
        }

        return $kept;
    }
}
