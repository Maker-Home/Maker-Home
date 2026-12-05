<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\SignInSession;
use App\Support\SignInPages\SampleAdmin;
use Carbon\CarbonImmutable;

/**
 * The development sign-in (docs/design.md OPS-37): the one decider of whether the second factor is stood
 * in for, which on a development machine it is for every person, so no one there is asked for one. A
 * development machine may hold a copy of a real database, whose people keep the second factors they set
 * up on the real host, which a developer testing as one of them cannot give.
 *
 * It answers only where the environment is named as a development machine ({@see SampleAdmin::isOffered()},
 * the one check of the environment, never a test run), so a real host asks as before. There a sign-in by
 * password, by anyone whose password was just checked, is recorded on its session as a development
 * sign-in ({@see SignInFactor::DevelopmentSignIn}), never as a second factor, whether or not the person has
 * a second factor set up, and that factor stays in place. The two timers of a role's powers run from it as
 * from a second factor (SEC-21), so the powers are live and signing in again brings them back. Every place
 * that would ask for the second factor asks this decider and asks nothing here: the step after the first
 * factor, a reauthentication, a change on the security page, a set-up or reset link, and the lead to set
 * one up. A reauthentication and the second factor given again take the password, and the second factor
 * given again records the development sign-in again. The password's own refusals are the password
 * check's, and stay as they are.
 */
final readonly class DevelopmentSignIns
{
    /**
     * @param  SampleAdmin  $sampleAdmin  Where the environment is named as a development machine.
     */
    public function __construct(private SampleAdmin $sampleAdmin) {}

    /**
     * Whether the second factor is stood in for here: true on a development machine, for every person,
     * where a sign-in by password is a development sign-in and nothing asks for a second factor; false
     * anywhere else.
     */
    public function standsInForSecondFactor(): bool
    {
        return $this->sampleAdmin->isOffered();
    }

    /**
     * When a session's development sign-in was last recorded, while it stands for the second factor here;
     * null where none was recorded, and anywhere but a development machine.
     *
     * @param  SignInSession  $session  A sign-in session.
     */
    public function provenAt(SignInSession $session): ?CarbonImmutable
    {
        return $this->standsInForSecondFactor() ? $session->provenAt(SignInFactor::DevelopmentSignIn) : null;
    }

    /**
     * Whether a session's development sign-in makes its person's role powers live now: it is a browser's,
     * one was recorded on it, and this is a development machine. A session of any other type proves
     * nothing.
     *
     * @param  SignInSession  $session  A browser's live session, with its person.
     */
    public function counts(SignInSession $session): bool
    {
        return $session->isBrowser() && $this->provenAt($session) !== null;
    }
}
