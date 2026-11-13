<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Support\SignInPages\Pause;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\RateLimiter;

/**
 * Wrong passwords for one address, counted by target (docs/design.md SEC-7, SEC-20, SEC-63): past a set
 * number in a window, every answer for that address is held back, longer for each wrong password more,
 * up to a ceiling, and none is ever refused. So guessing one person's password is slow from every
 * source at once, and nobody who knows the address can keep its owner from signing in.
 *
 * An address is counted by the fingerprint of its lower-case form, whether or not anyone signs in with
 * it, so the brake does the same for an address on file and one that is not (SEC-16). The counts are
 * Laravel's limiter's, in the cache, so they hold across every server process.
 */
final readonly class WrongPasswords
{
    /** How long the window of counted wrong passwords is, in seconds. */
    private const int WINDOW_SECONDS = 900;

    /** The first wait, in milliseconds, which doubles with each wrong password past the number. */
    private const int FIRST_WAIT_MILLISECONDS = 500;

    /** The longest wait, in milliseconds. */
    private const int LONGEST_WAIT_MILLISECONDS = 8000;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter.
     * @param  SettingsReader  $settings  How many wrong passwords go at full speed.
     * @param  Pause  $pause  Holds an answer back.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private Pause $pause,
    ) {}

    /**
     * Hold the answer for an address back as long as its wrong passwords ask.
     *
     * @param  string  $address  The address typed.
     */
    public function slowDown(string $address): void
    {
        $over = $this->limiter->attempts($this->key($address)) - $this->settings->integer(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING);
        $this->pause->for($this->waitAfter($over));
    }

    /**
     * Count a wrong password for an address.
     *
     * @param  string  $address  The address typed.
     */
    public function count(string $address): void
    {
        $this->limiter->hit($this->key($address), self::WINDOW_SECONDS);
    }

    /**
     * How long to wait, in milliseconds, after some wrong passwords past the number.
     *
     * @param  int  $over  How many past it; none or fewer is no wait.
     */
    public function waitAfter(int $over): int
    {
        if ($over <= 0) {
            return 0;
        }

        return min(self::LONGEST_WAIT_MILLISECONDS, self::FIRST_WAIT_MILLISECONDS * (2 ** min($over - 1, 8)));
    }

    /**
     * The limiter's key for an address.
     *
     * @param  string  $address  The address.
     */
    private function key(string $address): string
    {
        return 'signInPages:wrongPasswords:'.hash('sha256', mb_strtolower(trim($address)));
    }
}
