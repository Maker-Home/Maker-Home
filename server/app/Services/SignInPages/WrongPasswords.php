<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Support\SignInPages\Pause;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;

/**
 * Wrong passwords for one address, counted by target (docs/design.md SEC-7, SEC-20, SEC-63, R97): past a
 * set number in a window, every answer for that address is held back, longer for each wrong password
 * more, up to a ceiling, and none is ever refused. So guessing one person's password is slow from every
 * source at once, and nobody who knows the address can keep its owner from signing in.
 *
 * A guess is counted before it is checked, by the limiter's atomic count, and held back by the number
 * that count gives, so guesses sent together each wait longer than the one before; a guess found right
 * is taken back. The count is kept in the cache on the request's own connection, so a transaction that
 * rolled back would take it along: counting throws while a transaction is open, and a caller counts
 * first and opens its transaction afterwards.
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
     * @param  ConnectionInterface  $database  Whether a transaction is open.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private Pause $pause,
        private ConnectionInterface $database,
    ) {}

    /**
     * Count a guess at an address's password before it is checked, and hold the answer back as long as
     * the guesses counted so far ask.
     *
     * @param  string  $address  The address typed.
     *
     * @throws \LogicException When a transaction is open, which could take the count back.
     */
    public function guess(string $address): void
    {
        $this->outsideTransaction();
        $counted = $this->limiter->hit($this->key($address), self::WINDOW_SECONDS);
        $this->pause->for($this->waitAfter($counted - 1 - $this->settings->integer(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING)));
    }

    /**
     * Take back the count of a guess found right.
     *
     * @param  string  $address  The address typed.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function wasRight(string $address): void
    {
        $this->outsideTransaction();
        $key = $this->key($address);
        if ((int) $this->limiter->attempts($key) > 0) {
            $this->limiter->decrement($key, self::WINDOW_SECONDS);
        }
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
     * Refuse to count inside a transaction.
     *
     * @throws \LogicException When one is open.
     */
    private function outsideTransaction(): void
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException('A guess is counted outside any transaction, so no rollback takes the count back.');
        }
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
