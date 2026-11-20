<?php

declare(strict_types=1);

namespace Tests\Support\RateLimits;

use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\RateLimits\MadeLimit;
use App\Contracts\RateLimits\TargetLimit;
use App\Contracts\RateLimits\UnknownCodeLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\RateLimits\SourceLimiter;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\StoredValueSearch;
use Tests\Support\TableText;
use Tests\TestCase;

/**
 * A wrong guess at a secret, a code or an address, counted once (docs/design.md SEC-7, SEC-28, SEC-63): an
 * operation that takes one answers a wrong guess with its own refusal and writes it as one `badCredential`
 * event against the caller's address, and the rate limit step alone counts it, as a failure of the
 * operation's class. So a source is answered its own refusal for each of the class's failure number of
 * guesses, and past it a right one is answered `overLimit` with the seconds to the minute's end, before it
 * is looked at, and writes nothing; the next minute it goes through.
 *
 * A guess counted twice would hold the source before the number and fail the test. Nothing of what was sent is looked for in a way that
 * would print it.
 *
 * @phpstan-require-extends TestCase
 */
trait GuessesCountedOnce
{
    /** The failures a minute a test holds the class at. */
    private const int GUESSES = 3;

    /** The seconds into its minute the clock is stopped at. */
    private const int INTO_THE_MINUTE = 10;

    /** The log a test's calls write to. */
    private MemoryLogger $guessLog;

    /**
     * Hold a class at {@see GUESSES} failures a minute, with the clock stopped ten seconds into a minute and every call made from an address of the test's own.
     *
     * @param  RateLimitClass  $class  The operation's class.
     * @param  array<string, int>  $numbers  Other numbers the limiter reads, such as a count of the operation's
     *                                       own that would otherwise hold the right call first.
     * @return string The caller's address.
     */
    protected function countGuessesOf(RateLimitClass $class, array $numbers = []): string
    {
        $settings = new LimitSettings($this->app->make(SettingsReader::class), [
            ...$numbers,
            RateLimitSettings::failuresPerMinute($class) => self::GUESSES,
        ]);
        $this->app->when(SourceLimiter::class)->needs(SettingsReader::class)->give(static fn (): SettingsReader => $settings);
        foreach ([SourceLimiter::class, FailureLimit::class, TargetLimit::class, MadeLimit::class, UnknownCodeLimit::class] as $limiter) {
            $this->app->forgetInstance($limiter);
        }
        $this->guessLog = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->guessLog);
        $this->travelTo(now()->addMinute()->startOfMinute()->addSeconds(self::INTO_THE_MINUTE));
        $this->freezeTime();
        $address = '203.0.113.'.random_int(1, 254);
        $this->withServerVariables(['REMOTE_ADDR' => $address]);

        return $address;
    }

    /**
     * Make the class's number of wrong guesses, each answered with its own refusal and written once, then a
     * right call, held and writing nothing, then the right call again the next minute, which goes through.
     *
     * @param  string  $address  The caller's address, as {@see countGuessesOf()} gave it.
     * @param  \Closure(): TestResponse<Response>  $wrong  One wrong guess.
     * @param  array{0: int, 1: string}  $refused  The status and the code of the guess's own refusal.
     * @param  \Closure(): TestResponse<Response>  $right  The right call.
     * @param  int  $through  The status of the right call once it goes through.
     * @param  string  $sent  What the wrong guesses sent, looked for in the events, the log and the answers.
     * @param  ?\Closure(): int  $written  What the right call writes, counted; null for a call that writes nothing.
     * @param  ?\Closure(): TestResponse<Response>  $another  A call of the class by another person at the same
     *                                                        address, for a class counted by person or token; null
     *                                                        for a class counted by address.
     */
    protected function assertEachGuessCountedOnce(string $address, \Closure $wrong, array $refused, \Closure $right, int $through, string $sent, ?\Closure $written = null, ?\Closure $another = null): void
    {
        $events = $this->badCredentialsOf($address);
        $before = $written === null ? 0 : $written();
        for ($guess = 1; $guess <= self::GUESSES; $guess++) {
            $answer = $wrong();
            $this->assertSame($refused, [$answer->getStatusCode(), $answer->json('error.code')], "Wrong guess {$guess} is answered by its own refusal.");
            $this->assertFalse(StoredValueSearch::holds((string) $answer->getContent(), $sent), 'A refusal holds nothing of what was sent.');
        }
        $this->assertSame($events + self::GUESSES, $this->badCredentialsOf($address), 'Each wrong guess is one bad-credential event against the caller\'s address.');

        $held = $right();
        $this->assertSame([429, 'overLimit'], [$held->getStatusCode(), $held->json('error.code')], 'Past the class\'s failure number a right call is held before it is looked at.');
        $this->assertSame((string) (60 - self::INTO_THE_MINUTE), $held->headers->get('Retry-After'), 'The wait is the seconds to the end of the minute.');
        $this->assertSame($before, $written === null ? 0 : $written(), 'A held call writes nothing.');
        if ($another !== null) {
            $this->assertNotSame(429, $another()->getStatusCode(), 'Another person at the same address is not held.');
        }
        $this->assertFalse(TableText::anyHolds([WorkingTable::SecurityEvents->value], $sent), 'No security event holds what was sent.');
        $this->assertFalse(StoredValueSearch::holds(json_encode($this->guessLog->entries(), JSON_THROW_ON_ERROR), $sent), 'No log line holds what was sent.');

        $this->travel(1)->minutes();
        $this->assertSame($through, $right()->getStatusCode(), 'The next minute the right call goes through.');
    }

    /**
     * Hold an operation that takes a discount code to the one rule of what is recorded as a guess
     * ({@see DiscountRedemptions::isGuess()}): each guess, a code that does not exist, has ended or is
     * another person's, is refused `codeRefused` and written as one bad-credential event; a real code that
     * takes nothing off the call is refused the same and written as none. Each call is made in a minute of
     * its own, so the class's failure number holds none of them.
     *
     * @param  string  $address  The caller's address, as {@see countGuessesOf()} gave it.
     * @param  \Closure(string): TestResponse<Response>  $withCode  One call of the operation with a code.
     * @param  list<string>  $guesses  The codes that are guesses.
     * @param  string  $takesNothing  A real code the caller may use that takes nothing off the call.
     */
    protected function assertCodesRecordedByTheOneRule(string $address, \Closure $withCode, array $guesses, string $takesNothing): void
    {
        foreach ([...array_map(static fn (string $code): array => [$code, 1], $guesses), [$takesNothing, 0]] as [$code, $written]) {
            $this->travel(1)->minutes();
            $events = $this->badCredentialsOf($address);
            $answer = $withCode($code);
            $this->assertSame([422, 'codeRefused'], [$answer->getStatusCode(), $answer->json('error.code')], 'Every refused code is one answer.');
            $this->assertSame($events + $written, $this->badCredentialsOf($address), $written === 1 ? 'A guess is written as one bad-credential event.' : 'A real code that takes nothing off is no guess, and is not written as one.');
        }
    }

    /**
     * The bad-credential events counted against an address, in every window.
     *
     * @param  string  $address  The caller's address.
     */
    protected function badCredentialsOf(string $address): int
    {
        return (int) $this->app->make(WorkingStore::class)->table(WorkingTable::SecurityEvents)
            ->where('type', SecurityEventType::BadCredential->value)->where('subject', SourceLimiter::countedAs($address))->sum('count');
    }
}
