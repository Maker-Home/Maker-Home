<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Models\SecondFactor\RecoveryCode;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\SecondFactorSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\SecondFactor\ConcurrentSecondFactor;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Second-factor answers and changes sent together (docs/design.md SEC-2, SEC-59, R97, R98, R100, R128):
 * each runs in a process of its own on the database's cache and sessions, released together from a gate,
 * so they truly meet. Answers past the free ones at once check one and refuse the rest, the count up by
 * one; one code sent twice proves once; two removals of a person's last two factors leave no recovery
 * code; two changes sent with one reauthentication make one change; and a right code pressed twice signs the browser
 * in once and sends both presses on alike.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class SentTogetherTest extends SecondFactorPagesTestCase
{
    public function test_answers_past_the_free_ones_sent_together_check_one_and_the_count_goes_up_by_one(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $this->useDatabaseCache();
        $free = $this->settings->integer(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING);
        for ($answer = 0; $answer < $free; $answer++) {
            $this->assertSame('invalidArgument', $this->runTogether([['code', ['sessionId' => $session->public_id, 'code' => $this->wrongCode($made['secret'])]]])[0]);
        }
        $countKey = 'secondFactor.answers.'.hash('sha256', 'secondFactor:session:'.$session->public_id);

        $outcomes = $this->runTogether(array_fill(0, 4, ['code', ['sessionId' => $session->public_id, 'code' => $this->wrongCode($made['secret'])]]));

        $this->assertSame(['invalidArgument', 'overLimit', 'overLimit', 'overLimit'], $outcomes, 'One answer past the free ones is checked, and the rest wait.');
        $this->assertSame($free + 1, (int) $this->app->make(RateLimiter::class)->attempts($countKey), 'Each refused answer gave its place back.');
        $this->assertSame(1, DB::table('cache')->where('key', 'like', '%secondFactor.wait.%')->count(), 'One wait.');
    }

    public function test_one_code_sent_twice_together_proves_once(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $code = $this->nextCode($made['secret']);

        $outcomes = $this->runTogether(array_fill(0, 2, ['code', ['sessionId' => $session->public_id, 'code' => $code]]));

        $this->assertSame(['invalidArgument', 'proven'], $outcomes);
    }

    public function test_two_removals_of_a_persons_last_two_factors_together_leave_no_recovery_code(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Key', $registration->kept, $device->register($registration->forBrowser)));

        $outcomes = $this->runTogether([
            ['remove', ['authenticatorId' => $this->factors->authenticatorsOf($person)[0]->public_id]],
            ['remove', ['passkeyId' => $this->factors->passkeysOf($person)[0]->public_id]],
        ]);

        $this->assertSame(['removed', 'removed'], $outcomes);
        $this->assertFalse($this->factors->isSetUp($person));
        $this->assertSame(0, (new RecoveryCode)->newQuery()->where('person_id', $person->id)->count(), 'The second removal, made after the first, found no factor left and took the codes.');
    }

    public function test_two_changes_sent_together_with_one_reauthentication_make_one_change_and_send_the_other_to_the_step(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])])));

        $outcomes = $this->runTogether(array_fill(0, 2, ['page', $this->press('POST', '/signIn/security/secondFactor/recoveryCodes', [])]));

        $this->assertSame(['303 /signIn/secondFactor/change', '303 /signIn/security/secondFactor/recoveryCodes'], $outcomes, 'One reauthentication, one change.');
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($made['person']));
        $this->assertNotContains(true, array_map(fn (string $code): bool => $this->factors->useRecoveryCode($made['person'], $code), $made['recoveryCodes']), 'The set was replaced once.');
    }

    public function test_a_right_code_pressed_twice_together_signs_the_browser_in_once_and_sends_both_on_alike(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $code = $this->nextCode($made['secret']);

        $outcomes = $this->runTogether(array_fill(0, 2, ['page', $this->press('POST', '/signIn/secondFactor/code', ['code' => $code])]));

        $this->assertSame(['303 /signIn/security', '303 /signIn/security'], $outcomes);
        $this->assertCount(1, $this->sessionsOf($made['person']));
    }

    /**
     * What a process sends as this browser.
     *
     * @param  string  $method  The method.
     * @param  string  $path  The path.
     * @param  array<string, string>  $form  The form.
     * @return array<string, string|array<string, string>>
     */
    private function press(string $method, string $path, array $form): array
    {
        return ['method' => $method, 'path' => $path, 'form' => $form, 'cookieName' => self::COOKIE, 'cookie' => (string) $this->cookie, 'address' => $this->browserAddress];
    }

    /**
     * Run processes together, released at once from a gate, and what each printed, sorted.
     *
     * @param  list<array{0: string, 1: array<string, string|array<string, string>>}>  $runs  Each one's mode and facts.
     * @return list<string>
     */
    private function runTogether(array $runs): array
    {
        $gate = 'test.gate:secondFactor-'.bin2hex(random_bytes(4));
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($runs as [$mode, $facts]) {
            $process = proc_open([PHP_BINARY, '-r', ConcurrentSecondFactor::command($mode, $facts, $gate, $this->codes->getTimestamp() * $this->codes->getKeyRegeneration())], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $outcomes = [];
        foreach ($started as [$process, $pipes]) {
            $outcome = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$outcome} {$errors}");
            $this->assertSame('', $errors);
            $outcomes[] = $outcome;
        }
        sort($outcomes);

        return $outcomes;
    }

    /**
     * Use the database cache store from now on, as production and the processes do.
     */
    private function useDatabaseCache(): void
    {
        config(['cache.default' => 'database']);
        foreach (['cache', 'cache.store', Repository::class, RateLimiter::class] as $made) {
            $this->app->forgetInstance($made);
        }
    }
}
