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
use App\Support\SecondFactorPages\WaitingSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * A passkey or security key set up through a first-party frontend (docs/design.md SEC-2, SEC-59, R274,
 * API-13): begun once the fresh proof for it was given, and registered in the same browser, for the same
 * sign-in session, while the set-up waits there ({@see WaitingSetUp}).
 *
 * Beginning notes the set-up in the browser's session with whether the person had a second factor then,
 * and keeps what the server keeps of the registration's options there for the one answer
 * ({@see KeptInBrowser}); the options themselves are made by the second factor part for the address of
 * the request ({@see SecondFactorService::beginPasskey()}), so a passkey made through a frontend belongs
 * to that frontend's address. Registering takes the options back, used once, and hands the answer to the
 * second factor part, which verifies and stores it and makes the person's new recovery codes. Those are
 * answered to the caller and never kept in the session.
 *
 * A registration where no set-up waits, its time past, begun in another sign-in session, already
 * registered, or begun on the password alone by a person who has a second factor now (read under their
 * lock), is answered as not found: the set-up is begun again, with its proof (SEC-59). A wrong answer
 * leaves the set-up waiting with its options used, so the next try begins again too.
 *
 * The server's own pages run the same steps in their controllers (`FactorsPage::beginPasskey()`,
 * `PasskeyPage`), with a page's set-up id and return addresses beside them. It keeps no state and is
 * made anew for each request.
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
     * that waited there before, of either kind, is replaced.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The sign-in session the browser is signed in to.
     */
    public function begin(Request $request, SignInSession $session): PasskeyCeremony
    {
        $browser = $request->session();
        WaitingSetUp::passkey($browser, $session, $this->factors->isSetUp($session->person), $this->now());
        $ceremony = $this->factors->beginPasskey($session->person);
        KeptInBrowser::keepCeremony($browser, self::STEP, $ceremony->kept);

        return $ceremony;
    }

    /**
     * Register the passkey the browser made for the options {@see begin()} gave, in the same browser.
     *
     * @param  Request  $request  The request, with the browser's session.
     * @param  SignInSession  $session  The sign-in session the browser is signed in to.
     * @param  string  $name  What the person calls it.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @return FactorSetUp|Refusal A refusal with code `notFound` where no set-up waits for it (the set-up
     *                             is begun again), or `malformed` naming `name` for an empty or too long
     *                             name, or `passkey` for an answer that does not verify against the options.
     *
     * @throws \LogicException When a transaction is open, since the options' use is claimed before it.
     */
    public function register(Request $request, SignInSession $session, string $name, #[\SensitiveParameter] string $answer): FactorSetUp|Refusal
    {
        $browser = $request->session();
        $now = $this->now();
        if (! WaitingSetUp::passkeyWaits($browser, $session, $now)) {
            return self::noneWaits();
        }
        $hadSecondFactor = ! WaitingSetUp::begunWithoutSecondFactor($browser, $session, $now);
        $kept = KeptInBrowser::takeCeremony($browser, self::STEP) ?? '';
        $setUp = $this->factors->registerPasskey($session->person, $name, $kept, $answer, $session, $hadSecondFactor);
        if ($setUp instanceof Refusal && $setUp->code === RefusalCode::FreshProofNeeded) {
            WaitingSetUp::forget($browser);

            return self::noneWaits();
        }
        if ($setUp instanceof FactorSetUp) {
            WaitingSetUp::forget($browser);
        }

        return $setUp;
    }

    /**
     * The refusal of a registration for which no set-up waits: not found, as the set-up is a thing the
     * browser no longer holds, and begun again.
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
