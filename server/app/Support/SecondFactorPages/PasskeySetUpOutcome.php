<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Services\SecondFactorPages\PasskeySetUpFlows;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;

/**
 * Where registering a passkey or security key leaves a browser (docs/design.md SEC-2, SEC-59, R270), from
 * {@see PasskeySetUpFlows}: the passkey stored, with the person's new recovery codes, or the refusal that
 * says why not; and beside it the address the server's page sends the browser to next. An operation
 * answers the set-up or the refusal and reads no address.
 *
 * It is one of four. Registered: on to the page that shows the codes. No set-up waits, or a newer one
 * replaced the one the form was drawn for: on to the page of the one that waits, or the factors page, with
 * the line that says it was replaced where one was. Begun on the password alone by a person who has a
 * second factor now: the page goes to the step before the change of {@see $next}, where the factor is
 * given first, and the set-up is begun again (SEC-59). The answer did not verify: back to the form with
 * the refusal's words.
 */
final readonly class PasskeySetUpOutcome
{
    /**
     * @param  FactorSetUp|Refusal  $answer  The passkey stored, or why it was not.
     * @param  string  $next  Where the server's page sends the browser; for a set-up the person is to give
     *                        their second factor first, the change the step is asked before.
     * @param  bool  $back  Whether the page sends the browser back to its form with the refusal's words.
     * @param  bool  $factorFirst  Whether the page asks the second factor before the change of `$next`.
     * @param  ?string  $notice  The line the page shows at its address; null for none.
     */
    private function __construct(
        public FactorSetUp|Refusal $answer,
        public string $next,
        public bool $back,
        public bool $factorFirst,
        public ?string $notice,
    ) {}

    /**
     * The passkey is stored.
     *
     * @param  FactorSetUp  $setUp  The passkey, with the person's new recovery codes.
     */
    public static function registered(FactorSetUp $setUp): self
    {
        return new self($setUp, SecondFactorPagesAddresses::RECOVERY_CODES, false, false, null);
    }

    /**
     * The set-up the answer was for does not wait.
     *
     * @param  Refusal  $refusal  Why: a refusal with code `notFound`.
     * @param  string  $next  The page of the set-up that waits instead, or the factors page.
     * @param  ?string  $notice  The line that says a newer set-up replaced it; null where none waits.
     */
    public static function notWaiting(Refusal $refusal, string $next, ?string $notice): self
    {
        return new self($refusal, $next, false, false, $notice);
    }

    /**
     * The set-up was begun on the password alone and the person has a second factor now, so it is
     * forgotten and the factor is given before the change.
     *
     * @param  Refusal  $refusal  Why: a refusal with code `notFound`.
     * @param  string  $change  The address of the form whose change the step is asked before.
     */
    public static function factorFirst(Refusal $refusal, string $change): self
    {
        return new self($refusal, $change, false, true, null);
    }

    /**
     * The answer was refused: the form is drawn again with the refusal's words.
     *
     * @param  Refusal  $refusal  What was wrong.
     */
    public static function wrong(Refusal $refusal): self
    {
        return new self($refusal, SecondFactorPagesAddresses::PASSKEY, true, false, null);
    }
}
