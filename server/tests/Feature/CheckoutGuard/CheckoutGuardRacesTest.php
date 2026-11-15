<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Services\CheckoutGuard\CheckoutConditions;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\CheckoutGuard\ConcurrentCheckoutGuardWork;

/**
 * The checkout guard under requests at once (docs/design.md SEC-12, SEC-29, R228): each piece of work
 * runs in a process of its own, released together from a gate, so their writes truly meet. Declines
 * released together past the pause's number are each counted once, and make one pause, one alert of the
 * pause and one alert of the challenge; two admins pausing at once, both past their read before either
 * saves, are both answered the one pause, and neither meets a database error.
 *
 * Races, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class CheckoutGuardRacesTest extends CheckoutGuardTestCase
{
    /** How many declines are released together. */
    private const int DECLINES = 6;

    /** The test's gate, a session lock the work waits at. */
    private string $gate;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->gate = self::gateName();
    }

    public function test_declines_released_together_past_the_pause_count_exactly_and_make_one_pause_one_pause_alert_and_one_challenge_alert(): void
    {
        $settings = [
            CheckoutGuardSettings::SOURCE_DECLINES => 1,
            CheckoutGuardSettings::CHALLENGE_DECLINES => 2,
            CheckoutGuardSettings::PAUSE_DECLINES => 3,
            CheckoutGuardSettings::CHALLENGE_PLUGIN => $this->challengePlugin->id->value,
        ];
        foreach ($settings as $name => $value) {
            $this->settings->set($name, $value);
        }
        $this->decline(1, fn (int $i): CheckoutAttempt => $this->checkoutAttempt($this->ownEmail()));
        $conditions = $this->app->make(CheckoutConditions::class);
        $windowStart = $conditions->windowStart(CarbonImmutable::now());
        $this->assertSame(1, $conditions->allDeclines($windowStart), 'One decline is under the challenge\'s number.');
        $moment = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.uP');

        $outputs = $this->runTogether(array_map(
            fn (int $i): string => ConcurrentCheckoutGuardWork::decline($this->gate, $moment, $this->pluginRoot, $settings, $this->ids->next()->value, $this->ownAddress()),
            range(1, self::DECLINES),
        ));

        $posted = [];
        foreach ($outputs as $output) {
            $alerts = json_decode($output, true, 4, JSON_THROW_ON_ERROR);
            $this->assertIsArray($alerts, $output);
            array_push($posted, ...$alerts);
        }
        $this->assertSame(1 + self::DECLINES, $conditions->allDeclines($windowStart), 'Each decline counted once.');
        $this->assertSame(1, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
        $this->assertSame(CheckoutGuardPauseCause::Declines->value, DB::table('checkout_pauses')->whereNull('resumed_at')->value('cause'));
        $this->assertCount(1, array_filter($posted, static fn (mixed $text): bool => is_string($text) && str_contains($text, 'paused itself')), 'One alert of the pause.');
        $this->assertCount(1, array_filter($posted, static fn (mixed $text): bool => is_string($text) && str_contains($text, 'asks a challenge')), 'One alert of the challenge.');
        $this->assertCount(2, $posted);
    }

    public function test_two_admins_pausing_at_once_both_past_their_read_are_both_answered_the_one_pause(): void
    {
        $moment = CarbonImmutable::now()->utc()->format('Y-m-d\TH:i:s.uP');
        $readGate = self::gateName();
        $gatekeeper = $this->gatekeeper();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$readGate]);

        $outputs = $this->runTogether(
            [ConcurrentCheckoutGuardWork::pauseByHand($this->gate, $readGate, $moment, 'First.'), ConcurrentCheckoutGuardWork::pauseByHand($this->gate, $readGate, $moment, 'Second.')],
            static function (array $pipes) use ($gatekeeper, $readGate): void {
                foreach ($pipes as $pipe) {
                    self::assertSame("read\n", fgets($pipe), 'A pause did not read.');
                }
                $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$readGate]);
            },
        );

        $this->assertNotContains('databaseError', $outputs);
        $this->assertSame($outputs[0], $outputs[1], 'Both are answered the pause that holds.');
        $this->assertSame(1, DB::table('checkout_pauses')->whereNull('resumed_at')->count());
        $this->assertSame($outputs[0], DB::table('checkout_pauses')->whereNull('resumed_at')->value('public_id'));
    }

    /**
     * Start each piece of work in a process of its own, wait until each is ready at the gate, open the
     * gate, and read what each printed; every process must end well and print no error.
     *
     * @param  list<string>  $commands  The `php -r` code of each.
     * @param  ?\Closure(list<resource>): void  $whileRunning  What the test does once the gate is open, given each process's output.
     * @return list<string> What each printed after `ready`, in order.
     */
    private function runTogether(array $commands, ?\Closure $whileRunning = null): array
    {
        $gatekeeper = $this->gatekeeper();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$this->gate]);
        $running = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A piece of work did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$this->gate]);
        if ($whileRunning !== null) {
            $whileRunning(array_map(static fn (array $one): mixed => $one[1][1], $running));
        }
        $outputs = [];
        foreach ($running as [$process, $pipes]) {
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A piece of work failed: {$output} {$errors}");
            $this->assertSame('', $errors);
            $outputs[] = $output;
        }

        return $outputs;
    }

    /**
     * The name of a gate of the test's own, a session lock the work waits at.
     */
    private static function gateName(): string
    {
        return 'test.gate:checkoutGuard-'.bin2hex(random_bytes(4));
    }

    /**
     * A connection of the test's own to the run's database, which holds the gates.
     */
    private function gatekeeper(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
