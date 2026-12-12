<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Enums\RateLimits\SecurityEventType;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\AddressDetails;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * A password typed on a sign-in page, as every page that takes one checks it (docs/design.md SEC-7,
 * SEC-20, SEC-28, SEC-63, AUD-3, R97, R99): the sign-in page, the reauthentication's page and the security
 * pages.
 *
 * The guess is counted against the address it is for, with its source, before it is checked ({@see
 * WrongPasswords}); while a wait after that source's wrong guesses runs, or past the address's day of
 * wrong guesses from strangers, it is held, unchecked, and the page answers as it does a wrong password,
 * with the time left to wait or the words that say to use a link, the same for an address on file and
 * one that is not (R202, R240). A
 * right password, and a right one that is too short, are taken back off the count. A wrong one is recorded: a warning in the log naming the person's id where
 * the address named one and the keyed fingerprint of the address ({@see AddressFingerprints}), never the
 * address or the password; and a
 * security event of its own type against the caller's address, and another against the fingerprint of the
 * address it was typed for, so the watch alerts on many guesses from one source and on many sources guessing
 * at one account alike. The same work is
 * done for an address on file and one that is not (SEC-16). It runs outside any transaction, as the
 * count asks.
 */
final readonly class PasswordChecks
{
    /** What a browser is told whose password is not checked because of the day's wrong passwords at the address. */
    public const string PAST_CEILING = 'There have been too many wrong passwords for this address today, so a password typed for it here is not checked now. Get a link by email, or use a browser you have signed in with before.';

    /** What a right password that is too short is told. */
    public const string TOO_SHORT = 'Your password is shorter than your account now asks, so it no longer signs you in or confirms it is you. Get a link by email and choose a new one.';

    /**
     * @param  Passwords  $passwords  Checks the password.
     * @param  WrongPasswords  $wrongPasswords  Counts and slows guesses at one address.
     * @param  SecurityEvents  $events  Counts a wrong password against the caller's address and the address typed.
     * @param  LoggerInterface  $log  Where a wrong password is logged.
     * @param  AddressFingerprints  $fingerprints  The one form an address is named by.
     */
    public function __construct(
        private Passwords $passwords,
        private WrongPasswords $wrongPasswords,
        private SecurityEvents $events,
        private LoggerInterface $log,
        private AddressFingerprints $fingerprints,
    ) {}

    /**
     * Check a password typed for an address.
     *
     * @param  Request  $request  The page's request, for the caller's address.
     * @param  ?Person  $person  The person the address named, who may sign in; null for nobody.
     * @param  string  $countedAs  What guesses are counted against: the address typed, or the person's sign-in address.
     * @param  string  $password  The password typed.
     * @param  bool  $takesTemporary  Whether a temporary password an admin set is answered as one, as signing in
     *                                takes it ({@see Passwords::check()}).
     *
     * @throws \LogicException When a transaction is open.
     */
    public function check(Request $request, ?Person $person, string $countedAs, #[\SensitiveParameter] string $password, bool $takesTemporary = false): PasswordCheck
    {
        if (! $this->wrongPasswords->guess($request, $countedAs)) {
            return PasswordCheck::Held;
        }
        $checked = $this->passwords->check($person, $password, $takesTemporary);
        if ($checked !== PasswordCheck::Wrong) {
            $this->wrongPasswords->wasRight($request, $countedAs);

            return $checked;
        }
        $fingerprint = $this->fingerprints->of($countedAs);
        $this->log->warning('Wrong password on a sign-in page', [
            'personId' => $person?->public_id,
            'addressFingerprint' => $fingerprint,
            'page' => $request->path(),
        ]);
        $this->events->countRefusal(SecurityEventType::WrongPassword, AddressDetails::of($request)->callerAddress());
        $this->events->countRefusal(SecurityEventType::WrongPasswordForAddress, $fingerprint);

        return PasswordCheck::Wrong;
    }

    /**
     * What a page tells a person whose password was held: how long to wait before trying again.
     *
     * @param  Request  $request  The page's request.
     * @param  string  $countedAs  What the guess was counted against, as given to {@see check()}.
     */
    public function heldWords(Request $request, string $countedAs): string
    {
        if ($this->wrongPasswords->pastCeiling($request, $countedAs)) {
            return self::PAST_CEILING;
        }
        $seconds = $this->wrongPasswords->secondsLeft($request, $countedAs);

        return 'There have been too many wrong passwords for this address. Wait '.($seconds === 1 ? 'a second' : $seconds.' seconds').', then try again, or get a link by email.';
    }
}
