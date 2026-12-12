<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Services\SecondFactor\PasskeyCeremonies;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\Refusal;
use App\Support\SecondFactor\Guess;
use App\Support\SecondFactor\SecondFactorSettings;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;

/**
 * How second-factor answers are counted (docs/design.md SEC-2, SEC-20, SEC-63, R97, R98): before they
 * are checked, for the person over a day, the first few free, each wrong one past them making the next
 * wait from a minute, doubling, to an hour; a right answer clears it all; a session in which the second
 * factor was proven already counts for itself; and nothing is counted inside a transaction.
 */
final class SecondFactorGuessesTest extends SecondFactorTestCase
{
    /** @var list<string> The app's secret and time step of each code a test has sent. */
    private array $sent = [];

    public function test_past_the_free_answers_each_wrong_one_makes_the_next_wait_longer_from_any_session(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 2);
        $setUp = $this->withAuthenticator();
        $person = $setUp['person'];
        $session = $this->browserSession($person);
        $elsewhere = $this->browserSession($person);
        $right = $this->nextCode($setUp['secret']);

        $this->assertSame('invalidArgument', $this->refusal($this->checks->checkCode($session, '000000'))->code->value);
        $this->assertSame('invalidArgument', $this->refusal($this->checks->checkRecoveryCode($elsewhere, 'not-a-code'))->code->value, 'The free answers cost nothing.');
        $this->assertSame('invalidArgument', $this->refusal($this->checks->checkCode($session, '000000'))->code->value, 'The first answer past them is still checked.');
        $waiting = $this->refusal($this->checks->checkCode($elsewhere, $right));

        $this->assertSame('overLimit', $waiting->code->value, 'A right code is not checked while a wait runs, from any session.');
        $this->assertStringContainsString('a minute', $waiting->message);
        $this->assertNull($this->stored($elsewhere)->authenticator_code_proven_at);
        $this->assertSame(1, DB::table('security_events')->where('counted_by', 'target')->where('subject', 'secondFactor:'.$person->public_id)->count());
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS + 1)->seconds();
        $this->assertSame('invalidArgument', $this->refusal($this->checks->checkCode($session, '000000'))->code->value);
        $longer = $this->refusal($this->checks->checkCode($session, $right));
        $this->assertSame('overLimit', $longer->code->value);
        $this->assertStringContainsString('2 minutes', $longer->message, 'Each wrong answer past the free ones doubles the wait.');
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS + 1)->seconds();
        $this->assertSame('overLimit', $this->refusal($this->checks->checkCode($session, $right))->code->value, 'A minute is not enough after the second.');
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS)->seconds();
        $this->assertTrue($this->checks->checkCode($elsewhere, $right), 'The person is slowed, never locked out.');
        $this->assertNotNull($this->stored($elsewhere)->authenticator_code_proven_at);
    }

    public function test_the_wait_is_given_in_seconds_as_well_as_in_words_for_the_same_count(): void
    {
        $this->freezeTime();
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $setUp = $this->withAuthenticator();
        $person = $setUp['person'];
        $session = $this->browserSession($person);
        $wrong = $this->app->make(WrongAnswers::class);

        $this->assertSame(0, $wrong->secondsLeft($person, $session), 'No wait runs before any answer.');
        $first = $this->refusal($this->checks->checkCode($session, '000000'));
        $this->checks->checkCode($session, '000000');
        $held = $this->refusal($this->checks->checkCode($session, $this->nextCode($setUp['secret'])));

        $this->assertSame('overLimit', $held->code->value);
        $this->assertSame(WrongAnswers::FIRST_WAIT_SECONDS, $wrong->secondsLeft($person, $session));
        $this->assertSame(WrongAnswers::FIRST_WAIT_SECONDS, $wrong->waitOf($held, $person, $session));
        $this->assertSame(0, $wrong->waitOf($first, $person, $session), 'A wrong answer that was checked waits for nothing.');
        $this->assertSame(WrongAnswers::FIRST_WAIT_SECONDS, $wrong->secondsLeft($person), 'A session where no second factor was proven yet counts with the person.');
        $this->travel(20)->seconds();
        $this->assertSame(WrongAnswers::FIRST_WAIT_SECONDS - 20, $wrong->secondsLeft($person, $session), 'The seconds are what is left of the wait.');
        $this->travel(WrongAnswers::FIRST_WAIT_SECONDS)->seconds();
        $this->assertSame(0, $wrong->secondsLeft($person, $session));
        $this->assertSame(1, $wrong->waitOf($held, $person, $session), 'A refusal that says to wait always says at least a second.');
    }

    public function test_the_wait_grows_to_an_hour_and_no_more(): void
    {
        $this->assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600], array_map(WrongAnswers::waitAfter(...), range(1, 8)));
        $this->assertSame(WrongAnswers::LONGEST_WAIT_SECONDS, WrongAnswers::waitAfter(1000));
    }

    public function test_a_right_answer_clears_the_count_and_the_free_answers_are_free_again(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 2);
        $setUp = $this->withAuthenticator();
        $session = $this->browserSession($setUp['person']);

        $this->checks->checkCode($session, '000000');
        $this->checks->checkCode($session, '000000');
        $this->assertTrue($this->checks->checkCode($session, $this->nextCode($setUp['secret'])));
        $this->checks->checkCode($session, '000000');
        $second = $this->checks->checkCode($session, '000000');
        $third = $this->checks->checkCode($session, '000000');

        $this->assertSame('invalidArgument', $this->refusal($second)->code->value, 'The count began again after the right answer.');
        $this->assertSame('invalidArgument', $this->refusal($third)->code->value, 'The first answer past the free ones is checked.');
        $this->assertSame('overLimit', $this->refusal($this->checks->checkCode($session, '000000'))->code->value);
    }

    public function test_answers_sent_together_each_take_their_own_place_and_only_one_past_the_free_ones_is_checked(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $person = $this->withAuthenticator()['person'];
        $wrong = $this->app->make(WrongAnswers::class);

        $places = [];
        for ($sent = 0; $sent < 5; $sent++) {
            $places[] = $wrong->guess($person);
        }

        $checked = array_values(array_filter($places, static fn (Guess|Refusal $place): bool => $place instanceof Guess));
        $this->assertCount(2, $checked, 'Five answers counted before any is checked: the free one and the one that claims the wait.');
        foreach (array_slice($places, 2) as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame('overLimit', $refused->code->value);
        }
        $this->assertSame(2, $this->app->make(RateLimiter::class)->attempts('secondFactor.answers.'.hash('sha256', 'secondFactor:'.$person->public_id)), 'The places of the answers refused are given back.');
    }

    public function test_a_person_over_the_count_at_the_sign_in_step_still_proves_in_their_own_signed_in_browser(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $setUp = $this->withAuthenticator();
        $person = $setUp['person'];
        $owner = $this->callers->signedIn($person)['session'];
        $owner = $this->stored($owner);
        $this->assertNotNull($owner->secondFactorProvenAt());

        $this->checks->checkCode($person, '000000');
        $this->checks->checkCode($person, '000000');
        $this->assertSame('overLimit', $this->refusal($this->checks->checkCode($person, '000000'))->code->value, 'The guesser at the sign-in step waits.');
        $this->assertSame('overLimit', $this->refusal($this->checks->checkCode($this->browserSession($person), '000000'))->code->value, 'So does a session with no second factor proven.');

        $this->assertTrue($this->checks->checkCode($owner, $this->nextCode($setUp['secret'])), 'The owner\'s own signed-in browser counts for itself.');
    }

    public function test_a_check_a_set_up_and_a_ceremony_refuse_to_run_inside_a_transaction_and_count_nothing(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $setUp = $this->withAuthenticator();
        $person = $setUp['person'];
        $session = $this->browserSession($person);
        $challenge = $this->checks->beginPasskeyCheck($person);
        $secret = $this->factors->newAuthenticator($person)->secret;

        foreach ([
            fn (): mixed => $this->checks->checkCode($session, '000000'),
            fn (): mixed => $this->checks->checkRecoveryCode($session, $setUp['recoveryCodes'][0]),
            fn (): mixed => $this->checks->checkPasskey($person, $challenge->kept, '{}'),
            fn (): mixed => $this->factors->setUpAuthenticator($person, 'Tablet', $secret, '000000'),
        ] as $inside) {
            $threw = false;
            try {
                DB::transaction($inside);
            } catch (\LogicException) {
                $threw = true;
            }
            $this->assertTrue($threw, 'A count, a claim and a challenge\'s use are never written where a rollback would undo them.');
        }

        $this->assertSame('invalidArgument', $this->refusal($this->checks->checkCode($session, '000000'))->code->value, 'Nothing was counted inside.');
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($person));
    }

    public function test_a_code_and_a_count_written_to_the_database_cache_hold_after_the_caller_rolls_back(): void
    {
        $this->useDatabaseCache();
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $setUp = $this->withAuthenticator();
        $session = $this->browserSession($setUp['person']);
        $other = $this->browserSession($setUp['person']);
        $code = $this->nextCode($setUp['secret']);

        $this->assertTrue($this->checks->checkCode($session, $code));
        DB::beginTransaction();
        DB::rollBack();
        $again = $this->refusal($this->checks->checkCode($other, $code));
        $this->refusal($this->checks->checkCode($other, '000000'));

        $this->assertSame('invalidArgument', $again->code->value, 'The code stays used in the cache every process shares.');
        $this->assertGreaterThan(0, DB::table('cache')->where('key', 'like', '%secondFactor.codeUsed.%')->count());
        $this->assertSame('overLimit', $this->refusal($this->checks->checkCode($other, '000000'))->code->value, 'The count holds in the database store too.');
    }

    /**
     * A code of the app that the checker accepts now and no test has sent: the next time step's.
     *
     * @param  string  $secret  The app's secret.
     */
    private function nextCode(string $secret): string
    {
        $step = (int) $this->codes->getTimestamp() + 1;
        while (in_array($secret.'|'.$step, $this->sent, true)) {
            $step--;
        }
        $this->sent[] = $secret.'|'.$step;

        return $this->codes->oathTotp($secret, $step);
    }

    /**
     * The refusal a check gave.
     *
     * @param  true|Refusal  $answer  What the check answered.
     */
    private function refusal(true|Refusal $answer): Refusal
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer;
    }

    /**
     * Use the database cache store from now on, as production does, for the part's services.
     */
    private function useDatabaseCache(): void
    {
        config(['cache.default' => 'database']);
        foreach (['cache', 'cache.store', Repository::class, RateLimiter::class, WrongAnswers::class, PasskeyCeremonies::class, SecondFactorService::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class] as $made) {
            $this->app->forgetInstance($made);
        }
        $this->factors = $this->app->make(SecondFactorService::class);
        $this->checks = $this->app->make(SecondFactorChecks::class);
        $this->assertInstanceOf(DatabaseStore::class, $this->app->make(Repository::class)->getStore());
    }
}
