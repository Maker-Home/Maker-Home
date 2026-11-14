<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\RandomSource;
use App\Contracts\SignInPages\RecoveryStamps;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * Whether a browser has signed in before as the person whose sign-in address is typed (docs/design.md
 * SEC-20, SEC-63, R202): such a browser is counted apart from strangers, by counts of its own, for the
 * links emailed to that address and for wrong passwords at it.
 *
 * The browser's session on the sign-in pages keeps the fingerprints of the sign-in addresses it signed
 * in with, and only those: never an address, never who the person is; and a mark of its own, a random
 * value, which a known browser's counts are kept under. Both are kept across signing out, which gives
 * the browser a new session id, so signing out never starts a known browser's counts afresh; they go
 * when the browser's session does.
 *
 * A fingerprint is of the address ({@see AddressFingerprints}) with what taking the account back
 * changes ({@see RecoveryStamps}): when the person's password was last set and their latest change of
 * sign-in address. So a new password, or an undo of a moved address, makes a stranger of every browser
 * that signed in before it, an intruder's among them; the browser that made the change is noted again
 * as it makes it.
 */
final readonly class KnownBrowsers
{
    /** Where the fingerprints are kept in the browser's session. */
    public const string SESSION_KEY = 'signInPages.signedInAs';

    /** Where the browser's mark is kept in its session. */
    public const string MARK_KEY = 'signInPages.browserMark';

    /** The most fingerprints kept, the newest. */
    private const int MOST = 10;

    /** How many random bytes a mark has. */
    private const int MARK_BYTES = 16;

    /**
     * @param  RandomSource  $random  A browser's mark.
     * @param  AddressFingerprints  $fingerprints  The one form an address is noted by.
     * @param  RecoveryStamps  $stamps  What taking the account back changes.
     */
    public function __construct(
        private RandomSource $random,
        private AddressFingerprints $fingerprints,
        private RecoveryStamps $stamps,
    ) {}

    /**
     * Whether the browser has signed in with an address.
     *
     * @param  Request  $request  The page's request, with its browser session.
     * @param  string  $address  The address typed.
     */
    public function hasSignedInAs(Request $request, string $address): bool
    {
        return $request->hasSession() && in_array($this->fingerprint($address), $this->kept($request->session()), true);
    }

    /**
     * Note that the browser has signed in with an address, or is signed in as the person whose sign-in
     * address it is now.
     *
     * @param  Session  $session  The browser's session.
     * @param  string  $address  The person's sign-in address.
     */
    public function remember(Session $session, string $address): void
    {
        $fingerprint = $this->fingerprint($address);
        $kept = array_values(array_diff($this->kept($session), [$fingerprint]));
        $kept[] = $fingerprint;
        $session->put(self::SESSION_KEY, array_slice($kept, -self::MOST));
        $this->markOf($session);
    }

    /**
     * The fingerprints a session keeps.
     *
     * @param  Session  $session  The browser's session.
     * @return list<string>
     */
    public function kept(Session $session): array
    {
        $kept = $session->get(self::SESSION_KEY);

        return is_array($kept) ? array_values(array_filter($kept, 'is_string')) : [];
    }

    /**
     * The browser's mark, which its own counts are kept under, made the first time it is asked.
     *
     * @param  Session  $session  The browser's session.
     */
    public function markOf(Session $session): string
    {
        $mark = $session->get(self::MARK_KEY);
        if (is_string($mark) && $mark !== '') {
            return $mark;
        }
        $mark = bin2hex($this->random->bytes(self::MARK_BYTES));
        $session->put(self::MARK_KEY, $mark);

        return $mark;
    }

    /**
     * What a browser's session keeps that outlasts signing out: the fingerprints and the mark, to be put
     * back into the session that replaces it ({@see carryInto()}).
     *
     * @param  Session  $session  The browser's session, before it is started afresh.
     * @return array<string, mixed>
     */
    public function carried(Session $session): array
    {
        return array_filter([self::SESSION_KEY => $session->get(self::SESSION_KEY), self::MARK_KEY => $session->get(self::MARK_KEY)], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Put back what a session kept that outlasts signing out.
     *
     * @param  Session  $session  The browser's session, started afresh.
     * @param  array<string, mixed>  $carried  What {@see carried()} answered.
     */
    public function carryInto(Session $session, array $carried): void
    {
        foreach ($carried as $key => $value) {
            $session->put($key, $value);
        }
    }

    /**
     * The fingerprint of an address as its person's account stands now.
     *
     * @param  string  $address  The address.
     */
    private function fingerprint(string $address): string
    {
        return hash('sha256', 'signedInAs:'.$this->fingerprints->of($address)."\n".$this->stamps->stampFor($address));
    }
}
