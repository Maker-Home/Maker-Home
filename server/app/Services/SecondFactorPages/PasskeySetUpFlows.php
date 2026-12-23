<?php

declare(strict_types=1);

namespace App\Services\SecondFactorPages;

use App\Enums\Catalogue\RefusalCode;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyCeremony;
use App\Support\SecondFactorPages\KeptInBrowser;
use App\Support\SecondFactorPages\PasskeySetUpOutcome;
use App\Support\SecondFactorPages\SecondFactorPagesUrls;
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * A passkey or security key set up, on the server's own pages and through a first-party frontend alike
 * (SEC-2, SEC-59, SSO-13, API-13): the one home of its steps. It is begun once the reauthentication
 * for it was given, and registered in the same browser, for the same sign-in session, while the set-up
 * waits there.
 *
 * Beginning notes the set-up in the browser's session with whether the person had a second factor then,
 * and keeps what the server keeps of the registration's options there for the one answer; the options
 * themselves are made for the address of the request, so a passkey made through a frontend belongs to
 * that frontend's address. Registering takes the options back, used once, and the answer is verified and
 * stored with the person's new recovery codes, which are answered and never kept in the session. A
 * registration where no set-up waits, its time past, begun in another sign-in session, already
 * registered, or begun on the password alone by a person who has a second factor now (read under their
 * lock), is answered as not found: the set-up is begun again, with its reauthentication (SEC-59). A wrong
 * answer leaves the set-up waiting with its options used, so the next try begins again too. The two
 * halves of beginning can be taken apart: the set-up noted once, and the options made anew for each
 * drawing. A form drawn for a set-up that a newer one replaced is sent on to the one that waits, its
 * answer not checked. A registration answers a {@see PasskeySetUpOutcome}, which carries the address a
 * page goes to beside what an operation answers; the return addresses, and the recovery codes a page
 * keeps to show once, stay the page's. It keeps no state and is made anew for each request.
 */
final readonly class PasskeySetUpFlows
{
    /** The step the registration's options are kept under in the browser's session. */
    public const string STEP = 'register';

    /**
     * @param  SecondFactorService  $factors  Makes the options, and verifies and stores the passkey.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private SecondFactorService $factors,
        private ClockInterface $clock,
    ) {}

    /**
     * Begin a set-up in the browser the request names, for the sign-in session it is signed in to: the
     * options for the browser's call, leaving out the passkeys the person has at this address. A set-up
     * that waited there before, of either type, is replaced.
     *
     * @throws \LogicException When the set-up just noted does not wait, which it always does.
     */
    public function begin(Request $request, SignInSession $session): PasskeyCeremony
    {
        $this->note($request, $session);

        return $this->options($request, $session) ?? throw new \LogicException('A set-up just noted waits.');
    }

    /**
     * Note a set-up in the browser the request names, for the sign-in session it is signed in to, with
     * whether the person has a second factor now. A set-up that waited there before, of either type, is
     * replaced.
     */
    public function note(Request $request, SignInSession $session): void
    {
        WaitingSetUp::passkey($request->session(), $session, $this->factors->isSetUp($session->signedInPerson()), $this->now());
    }

    /**
     * The options for the browser's call, made anew for the set-up that waits, leaving out the passkeys
     * the person has at this address, and kept in the browser's session for the one answer in place of
     * any made before.
     *
     * @return ?PasskeyCeremony The options; null where no passkey set-up waits for this sign-in session.
     */
    public function options(Request $request, SignInSession $session): ?PasskeyCeremony
    {
        $browser = $request->session();
        if (! WaitingSetUp::passkeyWaits($browser, $session, $this->now())) {
            return null;
        }
        $ceremony = $this->factors->beginPasskey($session->signedInPerson());
        KeptInBrowser::keepCeremony($browser, self::STEP, $ceremony->kept);

        return $ceremony;
    }

    /**
     * Register the passkey the browser made for the options it was given, in the same browser.
     *
     * @param  string  $name  What the person calls it.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @return FactorSetUp|Refusal A refusal with code `notFound` where no set-up waits for it (the set-up
     *                             is begun again), or `invalidArgument` naming `name` for an empty or too long
     *                             name, or `passkey` for an answer that does not verify against the options.
     *
     * @throws \LogicException When a transaction is open, since the options' use is claimed before it.
     */
    public function register(Request $request, SignInSession $session, string $name, #[\SensitiveParameter] string $answer): FactorSetUp|Refusal
    {
        return $this->registered($request, $session, $name, $answer)->result;
    }

    /**
     * Register the passkey the browser made, and say where a page goes next.
     *
     * @param  string  $name  What the person calls it.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @param  ?string  $setUpId  The set-up a page's form was drawn for; null where the caller names none,
     *                            and the one that waits is meant.
     * @return PasskeySetUpOutcome Registered; not waiting, the set-up named replaced by a newer one or none
     *                             waiting; the factor to be given first, for a set-up begun on the password
     *                             alone by a person who has one now; or the answer refused, `invalidArgument`
     *                             naming `name` or `passkey`.
     *
     * @throws \LogicException When a transaction is open, since the options' use is claimed before it.
     */
    public function registered(Request $request, SignInSession $session, string $name, #[\SensitiveParameter] string $answer, ?string $setUpId = null): PasskeySetUpOutcome
    {
        $browser = $request->session();
        $now = $this->now();
        $other = $setUpId === null ? null : WaitingSetUp::otherThan($browser, $session, $setUpId, $now);
        if ($other !== null) {
            return PasskeySetUpOutcome::notWaiting(self::noneWaits(), $other, $other === SecondFactorPagesUrls::FACTORS ? null : WaitingSetUp::REPLACED);
        }
        if (! WaitingSetUp::passkeyWaits($browser, $session, $now)) {
            return PasskeySetUpOutcome::notWaiting(self::noneWaits(), SecondFactorPagesUrls::FACTORS, null);
        }
        $hadSecondFactor = ! WaitingSetUp::begunWithoutSecondFactor($browser, $session, $now);
        $kept = KeptInBrowser::takeCeremony($browser, self::STEP) ?? '';
        $setUp = $this->factors->registerPasskey($session->signedInPerson(), $name, $kept, $answer, $session, $hadSecondFactor);
        if ($setUp instanceof Refusal && $setUp->code === RefusalCode::ReauthenticationNeeded) {
            WaitingSetUp::forget($browser);

            return PasskeySetUpOutcome::factorFirst(self::noneWaits(), SecondFactorPagesUrls::PASSKEY);
        }
        if ($setUp instanceof Refusal) {
            return PasskeySetUpOutcome::wrong($setUp);
        }
        WaitingSetUp::forget($browser);

        return PasskeySetUpOutcome::registered($setUp);
    }

    /**
     * The refusal of a registration for which no set-up waits: not found, as the set-up is a thing the
     * browser does not hold, and begun again.
     */
    private static function noneWaits(): Refusal
    {
        return new Refusal(
            RefusalCode::NotFound,
            'No passkey set-up waits here any more. Begin it again.',
            'No passkey set-up waits in this browser for this sign-in session: none was begun, its time is past, it was registered or replaced, or it was begun on the password alone and the person has a second factor now (SEC-59).',
        );
    }

    /**
     * The time now.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
