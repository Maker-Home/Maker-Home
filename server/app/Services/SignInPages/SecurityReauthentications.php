<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\PasswordCheck;
use App\Enums\SignInPages\SecurityChange;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Support\SignIn\SignInSettings;
use App\Support\SignInPages\SecurityLinkMark;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * Whether a signed-in browser has proven again for one change on the security pages (docs/design.md
 * SEC-59, SEC-16, API-13, R91, R99): the one answer both the security page and the second factor's page
 * ask.
 *
 * A person proves with the password in use, sent with the form, or, whether or not they have a password,
 * with an emailed security reauthentication's link pressed in this browser, signed in to the session that asked,
 * within the setting `oneCallReauthenticationSeconds`, for exactly this change; the change uses the link's mark up.
 * A password reauthentication is recorded on the sign-in session, as an entry of its own. A person who has a
 * second factor is then also sent to the step after the first factor, which the caller asks.
 */
final readonly class SecurityReauthentications
{
    /**
     * @param  PasswordChecks  $passwords  Checks a password typed.
     * @param  SignInAddressRepository  $signInAddresses  What guesses at the person's password are counted against.
     * @param  SignInSessionRepository  $sessions  Records a password proven in the session.
     * @param  SettingsReader  $settings  How long a link's mark counts.
     * @param  ClockInterface  $clock  The time now.
     * @param  SignIns  $signIns  Knows the browser to the person's sign-in address as it is now.
     */
    public function __construct(
        private PasswordChecks $passwords,
        private SignInAddressRepository $signInAddresses,
        private SignInSessionRepository $sessions,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private SignIns $signIns,
    ) {}

    /**
     * Whether the browser has proven for a change: by the link's mark when the form sent no password,
     * which it uses up, or by the password the form sent. A form with no password and no mark waiting
     * is answered wrong at once, and nothing is counted, checked or logged.
     *
     * @param  Request  $request  The form's request, with the browser's session.
     * @param  SignInSession  $session  The browser's live sign-in session.
     * @param  SecurityChange  $change  The change asked.
     * @param  string  $password  The password in use, as typed; empty when the form sent none.
     *
     * @throws \LogicException When a transaction is open, since a guess is counted outside any.
     */
    public function check(Request $request, SignInSession $session, SecurityChange $change, #[\SensitiveParameter] string $password): PasswordCheck
    {
        if ($password === '') {
            return SecurityLinkMark::take($request->session(), $session, $change, $this->markSince()) ? PasswordCheck::Right : PasswordCheck::Wrong;
        }
        $person = $session->signedInPerson();
        $this->signIns->knowAsSignedIn($request, $person);
        $checked = $this->passwords->check($request, $person, $this->countedAs($person), $password);
        if ($checked === PasswordCheck::Right) {
            $this->sessions->verifyFactor($session, SignInFactor::Password);
        }

        return $checked;
    }

    /**
     * What the page tells a person whose password was held: how long to wait.
     *
     * @param  Request  $request  The form's request.
     * @param  SignInSession  $session  The browser's live sign-in session.
     */
    public function heldWords(Request $request, SignInSession $session): string
    {
        return $this->passwords->heldWords($request, $this->countedAs($session->signedInPerson()));
    }

    /**
     * Whether a link's mark waits in this browser for a change, so its form needs no password.
     *
     * @param  Request  $request  The page's request, with the browser's session.
     * @param  SignInSession  $session  The browser's live sign-in session.
     * @param  SecurityChange  $change  The change.
     */
    public function linkWaits(Request $request, SignInSession $session, SecurityChange $change): bool
    {
        return SecurityLinkMark::waits($request->session(), $session, $change, $this->markSince());
    }

    /**
     * What guesses at a person's password are counted against: their sign-in address, as on the sign-in
     * page, so guessing is slowed the same wherever it is tried.
     *
     * @param  Person  $person  The person.
     */
    public function countedAs(Person $person): string
    {
        return $this->signInAddresses->findForPerson($person)->value ?? $person->public_id;
    }

    /**
     * The earliest moment a link's mark still counts from.
     */
    private function markSince(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->subSeconds($this->settings->integer(SignInSettings::ONE_CALL_REAUTHENTICATION_SECONDS));
    }
}
