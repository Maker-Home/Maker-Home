<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;

/**
 * Whether a browser has signed in before as the person whose sign-in address is typed (docs/design.md
 * SEC-20, SEC-63): such a browser is not held to the limit on links emailed to that address.
 *
 * The browser's session on the sign-in pages keeps the fingerprints of the sign-in addresses it signed
 * in with, and only those: never an address, never who the person is. They are kept across signing out,
 * and go when the browser's session does.
 */
final readonly class KnownBrowsers
{
    /** Where the fingerprints are kept in the browser's session. */
    public const string SESSION_KEY = 'signInPages.signedInAs';

    /** The most fingerprints kept, the newest. */
    private const int MOST = 10;

    /**
     * Whether the browser has signed in with an address.
     *
     * @param  Request  $request  The page's request, with its browser session.
     * @param  string  $address  The address typed.
     */
    public function hasSignedInAs(Request $request, string $address): bool
    {
        return $request->hasSession() && in_array(self::fingerprint($address), $this->kept($request->session()), true);
    }

    /**
     * Note that the browser has signed in with an address.
     *
     * @param  Session  $session  The browser's session.
     * @param  string  $address  The person's sign-in address.
     */
    public function remember(Session $session, string $address): void
    {
        $kept = array_values(array_diff($this->kept($session), [self::fingerprint($address)]));
        $kept[] = self::fingerprint($address);
        $session->put(self::SESSION_KEY, array_slice($kept, -self::MOST));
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
     * The fingerprint of an address, ignoring case.
     *
     * @param  string  $address  The address.
     */
    private static function fingerprint(string $address): string
    {
        return hash('sha256', 'signedInAs:'.mb_strtolower(trim($address)));
    }
}
