<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Services\SignInPages\AddressFingerprints;
use App\Services\SignInPages\KnownBrowsers;
use App\Services\SignInPages\WrongPasswords;
use App\Support\Api\AddressDetails;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Psr\Clock\ClockInterface;
use Tests\Support\FixedRandomSource;
use Tests\Support\SignInPages\RecordingGuessHolds;
use Tests\Support\SignInPages\SetRecoveryStamps;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * Wrong passwords for one address, counted for the address and the source together (docs/design.md
 * SEC-20, SEC-63, R97, R202, R240), with Laravel's test time and a cache in memory.
 */
final class WrongPasswordsTest extends TestCase
{
    private const string ADDRESS = 'someone@example.org';

    private WrongPasswords $wrongPasswords;

    private KnownBrowsers $known;

    private RecordingGuessHolds $heldGuesses;

    private AddressFingerprints $fingerprints;

    private SetRecoveryStamps $stamps;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $cache = new Repository(new ArrayStore);
        $this->fingerprints = $this->app->make(AddressFingerprints::class);
        $this->stamps = new SetRecoveryStamps;
        $this->known = new KnownBrowsers(new FixedRandomSource, $this->fingerprints, $this->stamps);
        $this->heldGuesses = new RecordingGuessHolds;
        $this->wrongPasswords = new WrongPasswords(
            new RateLimiter($cache),
            $cache,
            new StaticSettings([
                SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING => 2,
                SignInPagesSettings::WRONG_PASSWORD_LONGEST_WAIT_SECONDS => 30,
                SignInPagesSettings::WRONG_PASSWORDS_PER_ADDRESS_PER_DAY => 5,
            ]),
            $this->known,
            $this->heldGuesses,
            $this->app->make(ClockInterface::class),
            $this->app->make(ConnectionResolverInterface::class),
            $this->fingerprints,
        );
    }

    public function test_right_guesses_past_the_free_number_never_hold(): void
    {
        $browser = self::browser('192.0.2.1');
        $this->wrongPasswords->guess($browser, self::ADDRESS);
        $this->wrongPasswords->guess($browser, self::ADDRESS);
        $checked = [];
        foreach (range(1, 4) as $guess) {
            $checked[] = $this->wrongPasswords->guess($browser, self::ADDRESS);
            $this->wrongPasswords->wasRight($browser, self::ADDRESS);
        }

        $this->assertSame(array_fill(0, 4, true), $checked, 'Past the two free wrong guesses, each right one is checked: it forgets the wait its own guess claimed.');
        $this->assertSame([], $this->heldGuesses->held);
    }

    public function test_no_count_or_held_guess_names_the_address(): void
    {
        $browser = self::browser('192.0.2.9');
        foreach (range(1, 4) as $guess) {
            $this->wrongPasswords->guess($browser, self::ADDRESS);
        }

        $this->assertNotSame([], $this->heldGuesses->held);
        foreach ($this->heldGuesses->held as $held) {
            $this->assertStringNotContainsString(self::ADDRESS, $held['subject']);
            $this->assertStringNotContainsString(hash('sha256', self::ADDRESS), $held['subject']);
        }
    }

    public function test_a_browser_is_a_stranger_again_once_its_persons_recovery_stamp_changes(): void
    {
        $session = self::newSession();
        $this->stamps->stamps[self::ADDRESS] = 'password:1';
        $this->known->remember($session, self::ADDRESS);
        foreach (range(1, 6) as $source) {
            $this->wrongPasswords->guess(self::browser('198.51.101.'.$source), self::ADDRESS);
        }
        $this->assertTrue($this->wrongPasswords->guess(self::browser('192.0.2.10', $session), self::ADDRESS), 'Known, it is checked past the ceiling.');

        $this->stamps->stamps[self::ADDRESS] = 'password:2';

        $this->assertFalse($this->wrongPasswords->guess(self::browser('192.0.2.10', $session), self::ADDRESS), 'After a new password it is a stranger, held by the ceiling.');
        $this->assertTrue($this->wrongPasswords->pastCeiling(self::browser('192.0.2.10', $session), self::ADDRESS));
    }

    public function test_past_the_free_guesses_one_guess_claims_the_wait_and_others_at_once_give_their_places_back(): void
    {
        $browser = self::browser('192.0.2.2');
        $this->wrongPasswords->guess($browser, self::ADDRESS);
        $this->wrongPasswords->guess($browser, self::ADDRESS);
        $this->assertTrue($this->wrongPasswords->guess($browser, self::ADDRESS), 'The first guess past the free ones is checked and claims the wait.');

        $this->travel(2)->seconds();
        $together = [$this->wrongPasswords->guess($browser, self::ADDRESS), $this->wrongPasswords->guess($browser, self::ADDRESS), $this->wrongPasswords->guess($browser, self::ADDRESS)];

        $this->assertSame([true, false, false], $together, 'Of the guesses arriving as a wait ends, one is checked.');
        $this->assertSame(4, $this->wrongPasswords->secondsLeft($browser, self::ADDRESS), 'The others gave their places back: the wait is the fourth guess\'s, not the sixth\'s.');
        $this->assertCount(2, $this->heldGuesses->held);
    }

    public function test_a_source_that_has_not_guessed_wrong_is_checked_while_another_waits(): void
    {
        $guesser = self::browser('192.0.2.3');
        foreach (range(1, 3) as $guess) {
            $this->wrongPasswords->guess($guesser, self::ADDRESS);
        }
        $this->assertFalse($this->wrongPasswords->guess($guesser, self::ADDRESS));

        $this->assertTrue($this->wrongPasswords->guess(self::browser('192.0.2.4'), self::ADDRESS));
        $this->assertTrue($this->wrongPasswords->guess(self::browser('2001:db8:50:1::9'), self::ADDRESS));
        $this->assertFalse($this->wrongPasswords->guess(self::browser('192.0.2.3'), self::ADDRESS), 'The guessing source is held whatever browser it sends from.');
    }

    public function test_an_ipv6_source_is_counted_by_its_64(): void
    {
        foreach (range(1, 3) as $guess) {
            $this->wrongPasswords->guess(self::browser('2001:db8:51:1::'.$guess), self::ADDRESS);
        }

        $this->assertFalse($this->wrongPasswords->guess(self::browser('2001:db8:51:1::ff'), self::ADDRESS));
    }

    public function test_a_known_browser_is_held_by_its_own_guesses_and_not_by_the_addresss(): void
    {
        $session = self::newSession();
        $this->known->remember($session, self::ADDRESS);
        $own = self::browser('192.0.2.5', $session);
        foreach (range(1, 6) as $source) {
            $this->wrongPasswords->guess(self::browser('198.51.100.'.$source), self::ADDRESS);
        }
        $this->assertTrue($this->wrongPasswords->pastCeiling(self::browser('198.51.100.9'), self::ADDRESS), 'Strangers reached the day\'s ceiling.');

        $this->assertTrue($this->wrongPasswords->guess($own, self::ADDRESS), 'The known browser is checked past the ceiling.');
        $this->assertFalse($this->wrongPasswords->pastCeiling($own, self::ADDRESS));
        $this->wrongPasswords->guess($own, self::ADDRESS);
        $this->wrongPasswords->guess($own, self::ADDRESS);
        $this->assertFalse($this->wrongPasswords->guess($own, self::ADDRESS), 'Its own guesses hold it.');
        $this->assertFalse($this->wrongPasswords->guess(self::browser('192.0.2.5', $session), self::ADDRESS), 'From any source it sends from.');
    }

    public function test_past_the_days_ceiling_a_new_source_is_held_and_the_next_day_it_is_checked(): void
    {
        foreach (range(1, 5) as $source) {
            $this->assertTrue($this->wrongPasswords->guess(self::browser('203.0.113.'.$source), self::ADDRESS));
        }

        $fresh = self::browser('203.0.113.99');
        $this->assertFalse($this->wrongPasswords->guess($fresh, self::ADDRESS));
        $this->assertTrue($this->wrongPasswords->pastCeiling($fresh, self::ADDRESS));
        $this->assertFalse($this->wrongPasswords->pastCeiling($fresh, 'another@example.org'), 'The ceiling is the address\'s alone.');

        $this->travel(1)->days();
        $this->travel(1)->seconds();
        $this->assertTrue($this->wrongPasswords->guess($fresh, self::ADDRESS));
    }

    public function test_a_right_guess_takes_its_place_back_off_the_days_ceiling(): void
    {
        foreach (range(1, 4) as $source) {
            $this->wrongPasswords->guess(self::browser('203.0.114.'.$source), self::ADDRESS);
        }
        foreach (range(1, 3) as $right) {
            $owner = self::browser('203.0.114.50');
            $this->assertTrue($this->wrongPasswords->guess($owner, self::ADDRESS));
            $this->wrongPasswords->wasRight($owner, self::ADDRESS);
        }

        $this->assertTrue($this->wrongPasswords->guess(self::browser('203.0.114.60'), self::ADDRESS));
        $this->assertFalse($this->wrongPasswords->guess(self::browser('203.0.114.61'), self::ADDRESS));
    }

    public function test_a_guess_is_never_counted_inside_a_transaction(): void
    {
        $database = $this->createStub(ConnectionInterface::class);
        $database->method('transactionLevel')->willReturn(1);
        $connections = $this->createStub(ConnectionResolverInterface::class);
        $connections->method('connection')->willReturn($database);
        $cache = new Repository(new ArrayStore);
        $wrongPasswords = new WrongPasswords(new RateLimiter($cache), $cache, new StaticSettings, $this->known, $this->heldGuesses, $this->app->make(ClockInterface::class), $connections, $this->fingerprints);

        $this->expectException(\LogicException::class);
        $wrongPasswords->guess(self::browser('192.0.2.7'), self::ADDRESS);
    }

    /**
     * A page's request from an address, with a browser session.
     *
     * @param  string  $from  The caller's address.
     * @param  ?Store  $session  The browser's session; a new one when none is given.
     */
    private static function browser(string $from, ?Store $session = null): Request
    {
        $request = Request::create('/signIn/password', 'POST');
        $request->setLaravelSession($session ?? self::newSession());
        (new AddressDetails($from))->keepOn($request);

        return $request;
    }

    /**
     * A new browser session.
     */
    private static function newSession(): Store
    {
        return new Store('signIn', new ArraySessionHandler(10));
    }
}
