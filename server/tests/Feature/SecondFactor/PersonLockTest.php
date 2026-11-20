<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\NamedLock;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\SignIn\SecondFactorStep;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SignIn\SignInFactor;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\RecoveryCode;
use App\Models\SignIn\SignInSession;
use App\Services\RateLimits\SecurityEvents;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SecondFactorPages\SecondFactorPagesStep;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\Guess;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SignInPages\SignInInProgress;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Support\SecondFactor\ClearedBetween;
use Tests\Support\SecondFactor\SetUpOutsideTransactions;
use Tests\Support\SecondFactor\ShortWaitLock;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Changes to one person's second factors are made one at a time (docs/design.md SEC-61, R100): each
 * set-up, removal, new set of recovery codes and reset takes the person's lock and reads what it decides
 * on under it. So with the lock held elsewhere each waits and then gives up, changing nothing; a removal
 * of a factor already removed writes no second entry and announces nothing; a reset of a person whose
 * factors are already gone answers `noSecondFactor`; and a refused answer's place given back after the
 * count was cleared never leaves an answer to be checked for free. The finish of a sign-in reads again
 * under the lock whether the person still has a second factor.
 */
final class PersonLockTest extends SecondFactorTestCase
{
    public function test_with_the_persons_lock_held_elsewhere_a_set_up_a_removal_new_codes_and_a_reset_wait_and_change_nothing(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $admin = $this->people->withSignIn();
        $this->app->forgetInstance(SecondFactorService::class);
        $this->app->instance(NamedLock::class, new ShortWaitLock($this->app->make(NamedLock::class)));
        $factors = $this->app->make(SecondFactorService::class);
        $authenticator = $factors->authenticatorsOf($person)[0];
        $secret = $factors->newAuthenticator($person)->secret;
        $holder = $this->otherConnection();
        $holder->beginTransaction();
        $holder->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['secondFactor.person.'.$person->id]);

        $refused = 0;
        foreach ([
            fn (): FactorSetUp|Refusal => $factors->setUpAuthenticator($person, 'Second phone', $secret, $this->codes->getCurrentOtp($secret)),
            function () use ($factors, $authenticator): void {
                $factors->removeAuthenticator($authenticator);
            },
            fn (): array => $factors->newRecoveryCodes($person),
            fn (): true|Refusal => $factors->reset($person, ActedBy::person($admin)),
        ] as $change) {
            try {
                $change();
            } catch (\RuntimeException) {
                $refused++;
            }
        }
        $holder->rollBack();

        $this->assertSame(4, $refused, 'Each waited for the person\'s lock and gave up.');
        $this->assertSame(1, (new Authenticator)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(10, (new RecoveryCode)->newQuery()->where('person_id', $person->id)->whereNull('used_at')->count());
        $this->assertSame([], $this->announced(HookName::SecondFactorRemoved));
        $this->assertSame([], $this->announced(HookName::SecondFactorReset));
    }

    public function test_the_finish_of_a_sign_in_waits_for_the_persons_lock_and_with_it_held_elsewhere_starts_no_session(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $this->app->forgetInstance(SecondFactorService::class);
        $this->app->instance(NamedLock::class, new ShortWaitLock($this->app->make(NamedLock::class)));
        $step = $this->app->make(SecondFactorStep::class);
        $signIn = new SignInInProgress($person->publicId(), SignInFactor::Password, CarbonImmutable::now());
        $holder = $this->otherConnection();
        $holder->beginTransaction();
        $holder->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['secondFactor.person.'.$person->id]);

        try {
            $step->finishSignIn($signIn, SignInFactor::AuthenticatorCode, CallerFixture::DEVICE, CallerFixture::ADDRESS);
            $this->fail('The finish waited for the person\'s lock and gave up.');
        } catch (\RuntimeException) {
        } finally {
            $holder->rollBack();
        }

        $this->assertSame(0, (new SignInSession)->newQuery()->where('person_id', $person->id)->count(), 'No session was started while a change of the person\'s factors held their lock.');
        $this->assertInstanceOf(SignInSession::class, $step->finishSignIn($signIn, SignInFactor::AuthenticatorCode, CallerFixture::DEVICE, CallerFixture::ADDRESS), 'With the lock free it finishes.');
    }

    public function test_the_finish_reads_again_under_the_persons_lock_whether_they_still_have_a_second_factor(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $this->app->instance(SecondFactorStates::class, new SetUpOutsideTransactions($this->app->make(ConnectionInterface::class)));
        $step = $this->app->build(SecondFactorPagesStep::class);
        $signIn = new SignInInProgress($person->publicId(), SignInFactor::Password, CarbonImmutable::now());
        $this->assertNotInstanceOf(Refusal::class, $step->personSigningIn($signIn), 'Read before the finish, the person still has one.');

        $finished = $step->finishSignIn($signIn, SignInFactor::AuthenticatorCode, CallerFixture::DEVICE, CallerFixture::ADDRESS);

        $this->assertInstanceOf(Refusal::class, $finished, 'A reset that committed before the lock was taken ends the sign-in.');
        $this->assertSame(RefusalCode::NoCredential, $finished->code);
        $this->assertSame(0, (new SignInSession)->newQuery()->where('person_id', $person->id)->count(), 'No session was started.');
    }

    public function test_a_set_up_begun_with_no_second_factor_is_refused_under_the_lock_once_the_person_has_one(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $codes = $this->factors->unusedRecoveryCodes($person);
        $secret = $this->factors->newAuthenticator($person)->secret;
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);

        $app = $this->factors->setUpAuthenticator($person, 'Newcomer\'s phone', $secret, $this->codes->getCurrentOtp($secret), hadSecondFactor: false);
        $key = $this->factors->registerPasskey($person, 'Newcomer\'s key', $registration->kept, $device->register($registration->forBrowser), hadSecondFactor: false);

        foreach ([$app, $key] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(RefusalCode::ReauthenticationNeeded, $refused->code);
        }
        $this->assertCount(1, $this->factors->authenticatorsOf($person), 'Nothing was stored.');
        $this->assertSame([], $this->factors->passkeysOf($person));
        $this->assertSame($codes, $this->factors->unusedRecoveryCodes($person), 'The recovery codes were not replaced.');
        $this->assertCount(1, $this->announced(HookName::SecondFactorSetUp), 'Only the first set-up was announced.');
        $again = $this->factors->newAuthenticator($person)->secret;
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->setUpAuthenticator($person, 'Second phone', $again, $this->codes->getCurrentOtp($again), hadSecondFactor: true), 'One begun with the second factor given goes on.');
    }

    public function test_a_removal_of_a_factor_removed_meanwhile_writes_nothing_and_a_reset_with_nothing_left_answers_no_second_factor(): void
    {
        $made = $this->withAuthenticator();
        $person = $made['person'];
        $stale = $this->factors->authenticatorsOf($person)[0];
        $this->factors->removeAuthenticator($this->factors->authenticatorsOf($person)[0]);

        $this->factors->removeAuthenticator($stale);
        $reset = $this->factors->reset($person, ActedBy::person($this->people->withSignIn()));

        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $stale->public_id)->where('action', 'deleted')->count(), 'One removal, one entry.');
        $this->assertCount(1, $this->announced(HookName::SecondFactorRemoved));
        $this->assertInstanceOf(Refusal::class, $reset);
        $this->assertSame('noSecondFactor', $reset->code->value);
        $this->assertSame([], $this->announced(HookName::SecondFactorReset), 'Nothing reset is announced as reset.');
    }

    public function test_a_place_given_back_after_a_right_answer_cleared_the_count_leaves_no_answer_free(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $person = $this->people->withSignIn();
        $limiter = new RateLimiter(new Repository(new ArrayStore));
        $countKey = 'secondFactor.answers.'.hash('sha256', 'secondFactor:'.$person->public_id);
        $wrong = new WrongAnswers(
            $limiter,
            new ClearedBetween(new ArrayStore, $limiter, $countKey),
            $this->settings,
            $this->app->make(SecurityEvents::class),
            $this->app->make(ClockInterface::class),
            $this->app->make(ConnectionResolverInterface::class),
        );
        $this->assertInstanceOf(Guess::class, $wrong->guess($person));

        $this->assertInstanceOf(Refusal::class, $wrong->guess($person), 'Another answer claimed the wait, and a right one then cleared the count.');

        $this->assertGreaterThanOrEqual(0, (int) $limiter->attempts($countKey), 'The count never goes below nought.');
        $this->assertInstanceOf(Guess::class, $wrong->guess($person));
        $this->assertSame(1, (int) $limiter->attempts($countKey), 'So the next answer is counted as the first, and not for free.');
    }

    /**
     * A second connection to the run's database, on which a test holds a lock.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
