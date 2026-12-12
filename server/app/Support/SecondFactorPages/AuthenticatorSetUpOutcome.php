<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Models\SecondFactor\Authenticator;
use App\Services\SecondFactorPages\AuthenticatorSetUpFlows;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;

/**
 * Where confirming an authenticator app with its first code leaves a browser (docs/design.md SEC-2,
 * SEC-59, R128, R270), from {@see AuthenticatorSetUpFlows}: the app stored,
 * with the person's new recovery codes; the same confirm pressed again once it went through; or the
 * refusal that says why not; and beside it the address the server's page sends the browser to next. An
 * operation answers the app or the refusal and reads no address.
 *
 * It is one of five. Confirmed: on to the page that shows the codes. Pressed again: the app the first
 * press stored, with no codes, since they are answered once; the page goes on to the codes, as the first
 * did. No set-up waits, or a newer one replaced the one the form was drawn for: on to the page of the one
 * that waits, or the factors page, with the line that says it was replaced where one was. Begun on the
 * password alone by a person who has a second factor now: the page goes to the step before the change of
 * `$next`, where the factor is given first, and the set-up is begun again (SEC-59). The code was wrong:
 * back to the form with the refusal's words and the seconds of any wait.
 */
final readonly class AuthenticatorSetUpOutcome
{
    /**
     * @param  Authenticator|Refusal  $result  The app stored, or why it was not.
     * @param  ?FactorSetUp  $setUp  The set-up with the new recovery codes, for the press that stored it; null otherwise.
     * @param  string  $next  Where the server's page sends the browser; for a set-up the person is to give
     *                        their second factor first, the change the step is asked before.
     * @param  bool  $back  Whether the page sends the browser back to its form with the refusal's words.
     * @param  bool  $factorFirst  Whether the page asks the second factor before the change of `$next`.
     * @param  bool  $pressedAgain  Whether this press is the same confirm pressed again once it went through.
     * @param  bool  $firstFactor  Whether the app stored is the person's first second factor.
     * @param  ?string  $notice  The line the page shows at its address; null for none.
     * @param  int  $waitSeconds  The seconds a wait after too many wrong answers still runs; 0 for none.
     */
    private function __construct(
        public Authenticator|Refusal $result,
        public ?FactorSetUp $setUp,
        public string $next,
        public bool $back,
        public bool $factorFirst,
        public bool $pressedAgain,
        public bool $firstFactor,
        public ?string $notice,
        public int $waitSeconds,
    ) {}

    /**
     * The app is stored.
     *
     * @param  Authenticator  $authenticator  The app stored.
     * @param  FactorSetUp  $setUp  The set-up, with the person's new recovery codes.
     * @param  bool  $firstFactor  Whether it is the person's first second factor.
     */
    public static function confirmed(Authenticator $authenticator, FactorSetUp $setUp, bool $firstFactor): self
    {
        return new self($authenticator, $setUp, SecondFactorPagesAddresses::RECOVERY_CODES, false, false, false, $firstFactor, null, 0);
    }

    /**
     * The same confirm pressed again once it went through: answered with the app the first stored, and no
     * codes.
     *
     * @param  Authenticator  $authenticator  The app the first press stored.
     */
    public static function pressedAgain(Authenticator $authenticator): self
    {
        return new self($authenticator, null, SecondFactorPagesAddresses::RECOVERY_CODES, false, false, true, false, null, 0);
    }

    /**
     * The set-up the code was for does not wait.
     *
     * @param  Refusal  $refusal  Why: a refusal with code `notFound`.
     * @param  string  $next  The page of the set-up that waits instead, or the factors page.
     * @param  ?string  $notice  The line that says a newer set-up replaced it; null where none waits.
     */
    public static function notWaiting(Refusal $refusal, string $next, ?string $notice): self
    {
        return new self($refusal, null, $next, false, false, false, false, $notice, 0);
    }

    /**
     * The set-up was begun on the password alone and the person has a second factor now, so it is
     * forgotten and the factor is given before the change.
     *
     * @param  Refusal  $refusal  Why: a refusal with code `notFound`.
     */
    public static function factorFirst(Refusal $refusal): self
    {
        return new self($refusal, null, SecondFactorPagesAddresses::AUTHENTICATOR, false, true, false, false, null, 0);
    }

    /**
     * The code or the name was refused: the form is drawn again with the refusal's words.
     *
     * @param  Refusal  $refusal  What was wrong.
     * @param  int  $waitSeconds  The seconds a wait after too many wrong answers still runs; 0 for none.
     */
    public static function wrong(Refusal $refusal, int $waitSeconds): self
    {
        return new self($refusal, null, SecondFactorPagesAddresses::AUTHENTICATOR, true, false, false, false, null, $waitSeconds);
    }
}
