<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Services\SignInPages\WrongPasswords;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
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
            $wrong->slowDown('Someone@Example.org');
            $wrong->count('someone@example.org');
        }
        $wrong->slowDown('SOMEONE@example.org');
        $wrong->slowDown('another@example.org');

        $this->assertSame([0, 0, 0, 500, 0], $pause->waits);
    }

    /**
     * The brake, slowing past two wrong passwords.
     *
     * @param  RecordingPause  $pause  Where its waits go.
     */
    private function wrongPasswords(RecordingPause $pause): WrongPasswords
    {
        return new WrongPasswords(new RateLimiter(new Repository(new ArrayStore)), new StaticSettings([SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING => 2]), $pause);
    }
}
