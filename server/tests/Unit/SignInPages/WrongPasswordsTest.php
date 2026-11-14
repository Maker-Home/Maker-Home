<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Services\SignInPages\WrongPasswords;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\SignInPages\RecordingPause;
use Tests\Support\StaticSettings;

/**
 * Wrong passwords for one address (docs/design.md SEC-20, SEC-63): answers go at full speed up to the
 * number, then wait longer for each wrong password more, up to a ceiling, and are never refused; the
 * count is by the address ignoring case, and another address is counted on its own.
 */
final class WrongPasswordsTest extends TestCase
{
    public function test_the_wait_doubles_past_the_number_up_to_a_ceiling(): void
    {
        $wrong = $this->wrongPasswords(new RecordingPause);

        $this->assertSame([0, 0, 500, 1000, 2000, 4000, 8000, 8000], array_map($wrong->waitAfter(...), [-1, 0, 1, 2, 3, 4, 5, 30]));
    }

    public function test_answers_slow_once_an_address_is_past_the_number_whatever_its_case_and_another_is_not(): void
    {
        $pause = new RecordingPause;
        $wrong = $this->wrongPasswords($pause);
        foreach ([1, 2, 3] as $try) {
            $wrong->guess('Someone@Example.org');
        }
        $wrong->guess('SOMEONE@example.org');
        $wrong->guess('another@example.org');

        $this->assertSame([0, 0, 0, 500, 0], $pause->waits);
    }

    public function test_guesses_sent_together_are_counted_before_they_are_checked_so_each_waits_longer_than_the_one_before(): void
    {
        $pause = new RecordingPause;
        $wrong = $this->wrongPasswords($pause);
        foreach (range(1, 6) as $guess) {
            $wrong->guess('together@example.org');
        }

        $this->assertSame([0, 0, 0, 500, 1000, 2000], $pause->waits, 'No guess waits for another to be checked before it is counted.');
    }

    public function test_a_right_password_is_taken_back_off_the_count(): void
    {
        $pause = new RecordingPause;
        $wrong = $this->wrongPasswords($pause);
        foreach (range(1, 5) as $guess) {
            $wrong->guess('owner@example.org');
            $wrong->wasRight('owner@example.org');
        }

        $this->assertSame([0, 0, 0, 0, 0], $pause->waits);
    }

    public function test_a_guess_is_not_counted_inside_a_transaction(): void
    {
        $wrong = $this->wrongPasswords(new RecordingPause, transactionLevel: 1);

        $this->expectException(\LogicException::class);
        $wrong->guess('someone@example.org');
    }

    /**
     * The brake, slowing past two wrong passwords.
     *
     * @param  RecordingPause  $pause  Where its waits go.
     * @param  int  $transactionLevel  How many transactions its connection says are open.
     */
    private function wrongPasswords(RecordingPause $pause, int $transactionLevel = 0): WrongPasswords
    {
        $database = $this->createStub(ConnectionInterface::class);
        $database->method('transactionLevel')->willReturn($transactionLevel);

        return new WrongPasswords(new RateLimiter(new Repository(new ArrayStore)), new StaticSettings([SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING => 2]), $pause, $database);
    }
}
