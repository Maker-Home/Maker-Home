<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SecondFactor\SecondFactorType;
use App\Services\RateLimits\SecurityEvents;
use App\Support\SecondFactorPages\SecondPress;
use Illuminate\Contracts\Cache\Repository;

/**
 * The right answer to the sign-in step pressed twice (docs/design.md SEC-2, R96, R98, R128): a press that
 * finishes a sign-in leaves a note, in the cache every server process shares and for
 * {@see SecondPress::SECONDS}, under the SHA-256 of each pages' session id the browser held, the one the
 * press came with and the one the browser was given, never an id itself. The note holds the sign-in
 * session the press started, where it sent the browser, and the SHA-256 of the way and the answer it
 * carried.
 *
 * A press that came through a first-party frontend with a browser handle the server did not know is
 * known by the SHA-256 of that handle as stated ({@see StepFlows::PRESSED_AS}), which is the fingerprint
 * the first press's note was kept under when that handle was its own: so the notes are kept and found by
 * fingerprint ({@see noteAs()}, {@see recallAs()}), and a session id is one way of coming to one.
 *
 * A later press with no sign-in in progress is looked up by its session id alone. The same answer finds
 * the note, and the browser is signed in again to that session. Any other answer forgets both notes and
 * is counted as a bad credential against the caller's address: so whoever holds the cookie of before the
 * sign-in has one guess at the first press's answer, never ten seconds of guesses unchecked, and nothing
 * signs them in.
 */
final readonly class SignInPresses
{
    /** What a note is kept under in the cache, before the hash of a session id. */
    private const string KEY = 'secondFactorPages.signInPressed.';

    /**
     * @param  Repository  $cache  The cache every server process shares.
     * @param  SecurityEvents  $events  Counts a press that came with another answer.
     */
    public function __construct(
        private Repository $cache,
        private SecurityEvents $events,
    ) {}

    /**
     * Note a press that finished a sign-in, once its transaction has committed.
     *
     * @param  list<string>  $sessionIds  The pages' session ids the browser held: the one the press came with, and the one it was given.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential.
     * @param  int  $sessionKey  The row key of the sign-in session the press started.
     * @param  string  $address  Where the press sent the browser.
     */
    public function note(#[\SensitiveParameter] array $sessionIds, SecondFactorType $way, #[\SensitiveParameter] string $answer, int $sessionKey, string $address): void
    {
        $this->noteAs(array_map(self::fingerprintOf(...), $sessionIds), $way, $answer, $sessionKey, $address);
    }

    /**
     * Note a press that finished a sign-in, under the fingerprints of the browser sessions it came with and
     * was given, once its transaction has committed.
     *
     * @param  list<string>  $fingerprints  The SHA-256 of each session id or handle the browser held, as hex.
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The code as typed, or the browser's credential.
     * @param  int  $sessionKey  The row key of the sign-in session the press started.
     * @param  string  $address  Where the press sent the browser.
     */
    public function noteAs(array $fingerprints, SecondFactorType $way, #[\SensitiveParameter] string $answer, int $sessionKey, string $address): void
    {
        $keys = array_values(array_unique(array_map(static fn (string $fingerprint): string => self::KEY.$fingerprint, $fingerprints)));
        $note = ['session' => $sessionKey, 'address' => $address, 'answer' => self::answerHash($way, $answer), 'keys' => $keys];
        foreach ($keys as $key) {
            $this->cache->put($key, $note, SecondPress::SECONDS);
        }
    }

    /**
     * The first press's sign-in session and address, for a press with no sign-in in progress that came
     * with the same answer and one of the session ids; null otherwise. A press that finds a note and came
     * with another answer forgets the note under both ids and is counted as a bad credential.
     *
     * @param  string  $sessionId  The pages' session id the press came with.
     * @param  SecondFactorType  $way  What it answered with.
     * @param  string  $answer  The code as typed, or the browser's credential.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @return ?array{session: int, address: string}
     */
    public function recall(#[\SensitiveParameter] string $sessionId, SecondFactorType $way, #[\SensitiveParameter] string $answer, string $callerAddress): ?array
    {
        return $this->recallAs(self::fingerprintOf($sessionId), $way, $answer, $callerAddress);
    }

    /**
     * The first press's sign-in session and address, for a press with no sign-in in progress that came
     * with the same answer and one of the fingerprints the note was kept under; null otherwise. A press that
     * finds a note and came with another answer forgets the note under every fingerprint and is counted as
     * a bad credential.
     *
     * @param  string  $fingerprint  The SHA-256 of the session id or handle the press came with, as hex.
     * @param  SecondFactorType  $way  What it answered with.
     * @param  string  $answer  The code as typed, or the browser's credential.
     * @param  string  $callerAddress  The caller's address, as the caller-address function gave it.
     * @return ?array{session: int, address: string}
     */
    public function recallAs(string $fingerprint, SecondFactorType $way, #[\SensitiveParameter] string $answer, string $callerAddress): ?array
    {
        $note = $this->cache->get(self::KEY.$fingerprint);
        if (! is_array($note)) {
            return null;
        }
        if (! is_int($note['session'] ?? null) || ! is_string($note['address'] ?? null) || ! is_string($note['answer'] ?? null)
            || ! hash_equals($note['answer'], self::answerHash($way, $answer))) {
            foreach (is_array($note['keys'] ?? null) ? $note['keys'] : [self::KEY.$fingerprint] as $key) {
                if (is_string($key)) {
                    $this->cache->forget($key);
                }
            }
            $this->events->countRefusal(SecurityEventType::BadCredential, $callerAddress);

            return null;
        }

        return ['session' => $note['session'], 'address' => $note['address']];
    }

    /**
     * The fingerprint of a pages' session id or a browser handle: its SHA-256, as hex, never the id.
     *
     * @param  string  $sessionId  The session id or handle.
     */
    public static function fingerprintOf(#[\SensitiveParameter] string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    /**
     * The SHA-256 of a way and an answer, as a note holds it.
     *
     * @param  SecondFactorType  $way  What the person answered with.
     * @param  string  $answer  The answer.
     */
    private static function answerHash(SecondFactorType $way, #[\SensitiveParameter] string $answer): string
    {
        return hash('sha256', $way->value."\0".$answer);
    }
}
