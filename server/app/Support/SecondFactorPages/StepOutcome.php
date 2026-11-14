<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Support\Refusal;

/**
 * Where a step after the first factor leaves a browser (docs/design.md SEC-2, API-13, R270): the state a
 * first-party operation answers and, beside it, the address the step's page sends the browser to. It is
 * one of three. The step was passed: the state says what comes next, signed in or a new password to
 * choose. The answer was wrong: the refusal says what was not right, and the page draws the step again.
 * The step has ended: the sign-in in progress ran out, or the link it was for no longer works, and the
 * refusal says so; the page goes on to its address with the notice, where there is one, as its status line.
 * A wrong answer held by a wait after too many carries the wait's seconds, which an operation answers as
 * `Retry-After` and a page, which says the wait in words, does not read.
 */
final readonly class StepOutcome
{
    /**
     * @param  ?FrontendSignInState  $state  Where the sign-in stands, once the step is passed; null otherwise.
     * @param  string  $address  The address on the sign-in pages the page sends the browser to.
     * @param  ?Refusal  $refusal  Why the step was not passed; null when it was.
     * @param  bool  $answeredWrong  Whether the answer was wrong and the step is to be drawn again.
     * @param  ?string  $notice  The line the page shows at its address; null for none.
     * @param  int  $waitSeconds  How long a wait after too many wrong answers still holds the next, in
     *                            seconds; nought where none does.
     */
    private function __construct(
        public ?FrontendSignInState $state,
        public string $address,
        public ?Refusal $refusal,
        public bool $answeredWrong,
        public ?string $notice,
        public int $waitSeconds = 0,
    ) {}

    /**
     * The step passed.
     *
     * @param  FrontendSignInState  $state  What comes next.
     * @param  string  $address  Where the page sends the browser.
     */
    public static function passed(FrontendSignInState $state, string $address): self
    {
        return new self($state, $address, null, false, null);
    }

    /**
     * The answer was wrong, or could not be checked now: the step is drawn again with the refusal.
     *
     * @param  Refusal  $refusal  The check's own refusal.
     * @param  string  $address  The step's page.
     * @param  int  $waitSeconds  For a refusal with code `overLimit`, the seconds its wait still runs; nought otherwise.
     */
    public static function wrong(Refusal $refusal, string $address, int $waitSeconds = 0): self
    {
        return new self(null, $address, $refusal, true, null, $waitSeconds);
    }

    /**
     * The step can no longer be passed.
     *
     * @param  Refusal  $refusal  Why: a refusal with code `signInRanOut`.
     * @param  string  $address  Where the page sends the browser instead.
     * @param  ?string  $notice  The line the page shows there; null for none.
     */
    public static function ended(Refusal $refusal, string $address, ?string $notice): self
    {
        return new self(null, $address, $refusal, false, $notice);
    }
}
