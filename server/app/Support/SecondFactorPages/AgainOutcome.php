<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Enums\FrontendSignIn\AuthenticationWay;
use App\Enums\FrontendSignIn\SecondFactorAgainState;
use App\Services\SecondFactorPages\AgainFlows;
use App\Support\Refusal;

/**
 * What a step of giving the second factor again answers (docs/design.md SEC-21, R127, R270), from
 * {@see AgainFlows}: what is asked, that it was given, that nothing is asked, or the refusal that says why
 * not; and beside it the address the server's page sends the browser to next. The page goes to the
 * address, back to its own form with the refusal's words where the outcome says so; an operation answers
 * the state, the ways or the refusal and reads no address. A wrong answer held by a wait after too many
 * carries the wait's seconds, which an operation answers as `Retry-After`.
 */
final readonly class AgainOutcome
{
    /**
     * @param  ?SecondFactorAgainState  $state  What is asked: `ask` with the ways, or `setUpDue`; null once
     *                                          given, when nothing is asked, and with a refusal.
     * @param  list<AuthenticationWay>  $ways  The ways the person can give it, for `ask`.
     * @param  bool  $given  Whether it was given, now or by a press moments ago.
     * @param  ?Refusal  $refusal  Why it was not given.
     * @param  ?string  $next  Where the server's page sends the browser; null where a page draws itself, or
     *                         where nothing waits to go back to.
     * @param  bool  $back  Whether the page sends the browser back to its form with the refusal's words.
     * @param  int  $waitSeconds  How long a wait after too many wrong answers still holds the next, in
     *                            seconds; nought where none does.
     */
    private function __construct(
        public ?SecondFactorAgainState $state,
        public array $ways,
        public bool $given,
        public ?Refusal $refusal,
        public ?string $next,
        public bool $back,
        public int $waitSeconds = 0,
    ) {}

    /**
     * The second factor is asked, in these ways.
     *
     * @param  list<AuthenticationWay>  $ways  The ways.
     */
    public static function ask(array $ways): self
    {
        return new self(SecondFactorAgainState::Ask, $ways, false, null, null, false);
    }

    /**
     * The person holds a role and has no second factor: one is to be set up first, which proves it.
     *
     * @param  string  $setUp  The page where it is set up.
     */
    public static function setUpDue(string $setUp): self
    {
        return new self(SecondFactorAgainState::SetUpDue, [], false, null, $setUp, false);
    }

    /**
     * It was given.
     *
     * @param  ?string  $back  The client's address with its state; null where no client sent the browser.
     */
    public static function given(?string $back): self
    {
        return new self(null, [], true, null, $back, false);
    }

    /**
     * Nothing is asked: the person holds no role and has no second factor, so no power waits on one.
     *
     * @param  ?string  $back  The client's address with its state; null where no client sent the browser.
     */
    public static function nothingAsked(?string $back): self
    {
        return new self(null, [], false, null, $back, false);
    }

    /**
     * A refusal on which the page goes on to another address.
     *
     * @param  Refusal  $refusal  Why.
     * @param  string  $next  Where the page goes.
     */
    public static function onTo(Refusal $refusal, string $next): self
    {
        return new self(null, [], false, $refusal, $next, false);
    }

    /**
     * A refusal of what was typed, on which the page goes back to its form with the refusal's words.
     *
     * @param  Refusal  $refusal  What was wrong.
     * @param  string  $form  The form's page.
     * @param  int  $waitSeconds  For a second factor's answer refused `overLimit`, the seconds its wait
     *                            still runs; nought otherwise.
     */
    public static function back(Refusal $refusal, string $form, int $waitSeconds = 0): self
    {
        return new self(null, [], false, $refusal, $form, true, $waitSeconds);
    }
}
