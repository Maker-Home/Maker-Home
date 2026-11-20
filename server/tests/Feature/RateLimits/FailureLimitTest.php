<?php

declare(strict_types=1);

namespace Tests\Feature\RateLimits;

use App\Contracts\CallerIdentifier;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Enums\RefusalType;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\CountTarget;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\RateLimit;
use App\Services\RateLimits\SecurityAlerts;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\PublicId;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MemoryLogger;
use Tests\Support\RateLimits\FailureSamples\AimedFailureSampleRequest;
use Tests\Support\RateLimits\FailureSamples\AnswerAimed;
use Tests\Support\RateLimits\FailureSamples\FailureSampleRequest;
use Tests\Support\RateLimits\FailureSamples\FailureSamples;
use Tests\Support\RateLimits\FailureSamples\FailureScript;
use Tests\Support\RateLimits\FailureSamples\KeyBesideRefusedToken;
use Tests\Support\RateLimits\LimiterStore;
use Tests\Support\StaticSettings;

/**
 * The failure limit, through the whole API layer with the clock stopped (docs/design.md SEC-7, SEC-28,
 * SEC-63): a call answered with a refusal of a type that fails is counted against its source, by the
 * source its class counts calls by, and past the class's number every call of the class from that source
 * is answered `overLimit` with the seconds to the minute's end, before its input is checked, counted as
 * neither a call nor a failure. An honest caller under the number is never held, a success clears
 * nothing, the minute ends the hold, a source never holds another, and nothing a caller can name as a
 * target is held. The failure that reaches the number is one security event, which alerts at once.
 */
final class FailureLimitTest extends RateLimitsTestCase
{
    /**
     * The statements the limiter sends its store for a call that succeeds, on the database store: five
     * for its calls' count, as before failures were counted, one for the failure counted before it ran
     * and one for the take back, each one statement of the store's table.
     */
    private const int STATEMENTS_OF_A_SUCCESS = 7;

    /** The statements for a call that fails: its calls' five, and the one of the failure, which is kept. */
    private const int STATEMENTS_OF_A_FAILURE = 6;

    private StaticSettings $settings;

    private FailureScript $script;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->useStaticSettings();
        $this->script = FailureSamples::register($this->app);
        $this->app->instance(CallerIdentifier::class, new KeyBesideRefusedToken($this->callers));
        $this->stopTheClock();
    }

    public function test_an_honest_caller_under_the_number_is_never_held_and_a_failing_one_is_held_at_it_before_its_input_is_looked_at(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 3);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $this->failOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        foreach ([1, 2, 3, 4, 5] as $success) {
            $this->succeedOnce(RateLimitClass::PublicReading);
        }
        $this->failOnce(RateLimitClass::PublicReading);
        $runs = $this->script->runs;
        $calls = $this->callsCounted(RateLimitClass::PublicReading, $address);

        $held = $this->callSample(RateLimitClass::PublicReading, ['word' => 'right']);
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame('60', $held->headers->get('Retry-After'), 'The seconds to the end of the minute of the failures.');
        $this->callSample(RateLimitClass::PublicReading, [])->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'right'], ['Authorization' => 'Bearer noSuchToken'])->assertStatus(429);

        $this->assertSame($runs, $this->script->runs, 'A held call reaches nothing of the operation.');
        $this->assertSame($calls, $this->callsCounted(RateLimitClass::PublicReading, $address), 'A held call is not counted as a call.');
        $this->assertSame(3, $this->overLimitRows(RateLimitClass::PublicReading, $address), 'Each held call is counted as over the class\'s limit.');
    }

    public function test_each_failing_type_is_counted_and_a_refusal_over_a_limit_an_unexpected_failure_an_unavailable_server_and_a_success_are_not(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1);
        foreach (RefusalType::cases() as $type) {
            $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
            $this->script->answer = self::refusalOf($type);
            $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(RefusalResponse::statusOf($type));

            $this->script->answer = null;
            $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus($type->isFailure() ? 429 : 200);
        }

        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callSample(RateLimitClass::PublicReading, [])->assertStatus(400);
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->script->answer = new \RuntimeException('Failed on purpose.');
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(500);
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(500);
        $this->script->answer = null;
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(200);

        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        foreach ([1, 2, 3] as $success) {
            $this->succeedOnce(RateLimitClass::PublicReading);
        }
    }

    public function test_a_success_clears_nothing_and_the_minute_ends_the_hold_which_reaching_the_number_again_starts_again_for_a_minute(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);

        $this->failOnce(RateLimitClass::PublicReading);
        $this->succeedOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->heldOnce(RateLimitClass::PublicReading, '60');

        $this->travel(59)->seconds();
        $this->heldOnce(RateLimitClass::PublicReading, '1');
        $this->travel(2)->seconds();
        $this->succeedOnce(RateLimitClass::PublicReading);

        $this->failOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->heldOnce(RateLimitClass::PublicReading, '59');
        $this->travel(30)->seconds();
        $this->heldOnce(RateLimitClass::PublicReading, '29');
        $this->travel(29)->seconds();
        $this->succeedOnce(RateLimitClass::PublicReading);
    }

    public function test_a_held_caller_is_free_when_its_minute_ends_whatever_succeeded_before_and_is_told_the_true_wait_each_time(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 3);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);

        foreach ([1, 2, 3, 4] as $success) {
            $this->succeedOnce(RateLimitClass::PublicReading);
        }
        $this->travel(50)->seconds();
        $this->succeedOnce(RateLimitClass::PublicReading);
        $this->travel(5)->seconds();
        foreach ([1, 2, 3] as $failure) {
            $this->failOnce(RateLimitClass::PublicReading);
        }
        $this->heldOnce(RateLimitClass::PublicReading, '5');
        $this->travel(2)->seconds();
        $this->heldOnce(RateLimitClass::PublicReading, '3');
        $this->travel(2)->seconds();
        $this->heldOnce(RateLimitClass::PublicReading, '1');
        $this->travel(1)->seconds();
        $this->succeedOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->succeedOnce(RateLimitClass::PublicReading);
    }

    public function test_failures_are_counted_by_person_by_a_personal_token_apart_from_its_person_by_key_and_by_address_and_never_hold_another(): void
    {
        foreach ([RateLimitClass::SignedInMember, RateLimitClass::Admin, RateLimitClass::PublicReading] as $class) {
            $this->settings->set(RateLimitSettings::failuresPerMinute($class), 2);
        }
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        [$personId, $person] = $this->person();
        [, $other] = $this->person();
        $this->callers->accept('personal', new Caller(CredentialType::PersonalToken, $personId, $this->ids->next(), [TokenScope::Everything]));
        $this->callers->accept('key', new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next()));
        $this->callers->accept('otherKey', new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->ids->next()));

        $this->failOnce(RateLimitClass::SignedInMember, $person);
        $this->failOnce(RateLimitClass::SignedInMember, $person);
        $this->heldOnce(RateLimitClass::SignedInMember, '60', $person);
        $this->succeedOnce(RateLimitClass::SignedInMember, ['Authorization' => 'Bearer personal']);
        $this->succeedOnce(RateLimitClass::SignedInMember, $other);
        $this->succeedOnce(RateLimitClass::SignedInMember);
        $this->succeedOnce(RateLimitClass::Admin, $person);

        $this->failOnce(RateLimitClass::Admin, ['Authorization' => 'Bearer key']);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->failOnce(RateLimitClass::Admin, ['Authorization' => 'Bearer key']);
        $this->heldOnce(RateLimitClass::Admin, '60', ['Authorization' => 'Bearer key']);
        $this->succeedOnce(RateLimitClass::Admin, ['Authorization' => 'Bearer otherKey']);
        $this->succeedOnce(RateLimitClass::Admin);

        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->heldOnce(RateLimitClass::PublicReading, '60');
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->succeedOnce(RateLimitClass::PublicReading);
    }

    public function test_the_address_a_frontends_key_states_is_counted_and_holds_no_other_address_it_states(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $keyId = $this->ids->next();
        $this->permissions->hold($keyId, Permission::SystemCallerAddressState);
        $this->callers->accept('frontendKey', new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId));
        [$one, $two] = [$this->ownAddress(), $this->ownAddress()];
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $as = static fn (string $address): array => ['Authorization' => 'Bearer frontendKey', 'MH-Caller-Address' => $address];

        $this->failOnce(RateLimitClass::PublicReading, $as($one));
        $this->failOnce(RateLimitClass::PublicReading, $as($one));
        $this->heldOnce(RateLimitClass::PublicReading, '60', $as($one));
        $this->succeedOnce(RateLimitClass::PublicReading, $as($two));
        $this->succeedOnce(RateLimitClass::PublicReading);
    }

    public function test_failures_aimed_at_one_target_from_many_sources_never_hold_that_target(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 2);
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1000);
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::post('/failureSamples/aimed', AnswerAimed::class)->middleware([
                CheckPermission::public(),
                RateLimit::using(RateLimitClass::SignIn),
                CountTarget::field('account'),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::none(),
                DeclareRefusals::using(...FailureSamples::DECLARED),
            ]);
        });
        $this->script->answer = self::refusalOf(RefusalType::Rule);

        foreach ([1, 2, 3, 4, 5, 6] as $source) {
            $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
            $this->postJson('/api/v1/failureSamples/aimed', ['account' => 7])->assertStatus(422);
            $this->app->forgetInstance(AimedFailureSampleRequest::class);
        }
        $this->script->answer = null;
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->postJson('/api/v1/failureSamples/aimed', ['account' => 7])->assertStatus(200);
    }

    public function test_the_failure_that_reaches_the_number_is_one_event_a_minute_naming_the_class_and_the_source_which_alerts_at_once(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $this->failOnce(RateLimitClass::PublicReading);
        $this->assertSame(0, $this->reachedEvents($address), 'Under the number nothing is told.');
        $this->failOnce(RateLimitClass::PublicReading);
        $this->heldOnce(RateLimitClass::PublicReading, '60');
        $this->heldOnce(RateLimitClass::PublicReading, '60');

        $rows = DB::table('security_events')->where('type', SecurityEventType::FailureLimitReached->value)->where('subject', $address)->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertNotNull($row);
        $this->assertSame([1, 'publicReading', 'address'], [(int) $row->count, $row->rate_limit_class, $row->counted_by]);
        $this->assertInstanceOf(PublicId::class, $this->app->make(SecurityAlerts::class)->itemId(SecurityEventType::FailureLimitReached, 'publicReading', CountedBy::Address->value, $address), 'It is an item for the admins at once.');

        $this->travel(61)->seconds();
        $this->failOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->assertSame(2, $this->reachedEvents($address), 'Reaching it again in a new minute is told again.');
    }

    public function test_a_refused_credential_is_a_failure_of_the_routes_class_against_the_address_and_is_still_written_as_a_bad_credential(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::Admin), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);
        $bad = ['Authorization' => 'Bearer noSuchToken'];

        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad)->assertStatus(401);
        $held = $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad);

        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame('60', $held->headers->get('Retry-After'));
        $this->assertSame(3, (int) DB::table('security_events')->where('type', SecurityEventType::BadCredential->value)->where('subject', $address)->sum('count'));
        $this->heldOnce(RateLimitClass::Admin, '60');
        $this->succeedOnce(RateLimitClass::SignedInMember);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->callOperation('GET', '/api/v1/blockedAddresses', headers: $bad)->assertStatus(401);
    }

    public function test_a_token_refused_beside_a_good_frontends_key_is_counted_at_the_address_the_key_states(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $keyId = $this->ids->next();
        $this->permissions->hold($keyId, Permission::SystemCallerAddressState);
        [$one, $two] = [$this->ownAddress(), $this->ownAddress()];
        $this->withServerVariables(['REMOTE_ADDR' => $connection = $this->ownAddress()]);
        $as = static fn (string $address): array => [KeyBesideRefusedToken::HEADER => $keyId->value, 'Authorization' => 'Bearer ended', 'MH-Caller-Address' => $address];

        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'], $as($one))->assertStatus(401);
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'], $as($one))->assertStatus(401);
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'], $as($one))->assertStatus(429);
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'], $as($two))->assertStatus(401);
        $this->assertSame(0, (int) DB::table('security_events')->where('type', SecurityEventType::BadCredential->value)->where('subject', $connection)->sum('count'), 'The frontend\'s own address is not counted.');
    }

    public function test_a_failure_counted_where_the_operation_rolls_back_stands(): void
    {
        LimiterStore::use($this->app, 'database');
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);

        $this->failOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);

        $this->heldOnce(RateLimitClass::PublicReading, '60');
    }

    public function test_a_class_that_counts_what_is_made_counts_failures_and_the_webhook_doors_class_is_neither_asked_nor_counted(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::ClassScheduling), 2);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::IncomingNotification), 1);
        [, $person] = $this->person();
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $this->failOnce(RateLimitClass::ClassScheduling, $person);
        $this->failOnce(RateLimitClass::ClassScheduling, $person);
        $this->heldOnce(RateLimitClass::ClassScheduling, '60', $person);

        foreach ([1, 2, 3] as $refused) {
            $this->failOnce(RateLimitClass::IncomingNotification);
        }
        $this->succeedOnce(RateLimitClass::IncomingNotification);
        $this->assertSame(0, (int) DB::table('security_events')->where('type', SecurityEventType::FailureLimitReached->value)
            ->where('rate_limit_class', RateLimitClass::IncomingNotification->value)->where('subject', $address)->count());
    }

    public function test_a_call_that_ends_in_a_failure_of_the_server_or_succeeds_leaves_no_failure_counted(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $address = $this->ownAddress()]);

        $this->script->answer = new \RuntimeException('Failed on purpose.');
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(500);
        $this->assertSame(0, $this->failuresCounted($address));
        $this->script->answer = self::refusalOf(RefusalType::Unavailable);
        $this->callSample(RateLimitClass::PublicReading, ['word' => 'any'])->assertStatus(503);
        $this->succeedOnce(RateLimitClass::PublicReading);
        $this->assertSame(0, $this->failuresCounted($address));
        $this->failOnce(RateLimitClass::PublicReading);
        $this->assertSame(1, $this->failuresCounted($address));
    }

    public function test_a_failure_limit_reached_that_cannot_be_written_leaves_the_calls_own_answer_and_is_logged(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->app->forgetInstance(SourceLimiter::class);
        $this->app->forgetInstance(FailureLimit::class);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $schema = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $schema->exec("CREATE FUNCTION test_refuse_failure_limit_reached() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF NEW.type = 'failureLimitReached' THEN RAISE EXCEPTION 'refused on purpose'; END IF; RETURN NEW; END $$");
        $schema->exec('CREATE TRIGGER test_refuse_failure_limit_reached BEFORE INSERT ON security_events FOR EACH ROW EXECUTE FUNCTION test_refuse_failure_limit_reached()');
        try {
            $this->failOnce(RateLimitClass::PublicReading);
        } finally {
            $schema->exec('DROP TRIGGER test_refuse_failure_limit_reached ON security_events');
            $schema->exec('DROP FUNCTION test_refuse_failure_limit_reached()');
        }

        $this->assertTrue($log->has('warning', 'A failure limit reached could not be written as a security event'));
        $this->heldOnce(RateLimitClass::PublicReading, '60');
    }

    public function test_a_guess_an_operation_refuses_is_one_bad_credential_event_by_the_64_past_a_rollback_and_counts_nothing(): void
    {
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 1);
        $prefix = $this->ownIpv6Prefix();
        $failures = $this->app->make(FailureLimit::class);

        DB::beginTransaction();
        $failures->recordRefusedCredential($prefix.'::1');
        DB::rollBack();
        DB::transaction(static fn (): null => $failures->recordRefusedCredential($prefix.':ffff::2'));
        $failures->recordRefusedCredential($prefix.'::3');

        $this->assertSame(3, (int) DB::table('security_events')->where('type', SecurityEventType::BadCredential->value)->where('subject', $prefix.'::/64')->sum('count'), 'Each is written once, by its /64, though its transaction rolled back.');
        // Recording counts no failure: under a number of one, the address's first call goes through, and
        // only its first failure holds it.
        $this->withServerVariables(['REMOTE_ADDR' => $prefix.'::4']);
        $this->succeedOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);
        $this->heldOnce(RateLimitClass::PublicReading, '60');
    }

    public function test_what_a_call_costs_the_limiters_store(): void
    {
        LimiterStore::use($this->app, 'database');
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 5);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $this->succeedOnce(RateLimitClass::PublicReading);
        $this->failOnce(RateLimitClass::PublicReading);

        $success = $this->cacheStatementsOf(fn (): null => $this->succeedOnce(RateLimitClass::PublicReading));
        $failure = $this->cacheStatementsOf(fn (): null => $this->failOnce(RateLimitClass::PublicReading));

        $this->assertSame([self::STATEMENTS_OF_A_SUCCESS, self::STATEMENTS_OF_A_FAILURE], [$success, $failure], 'The limiter\'s statements for a success and for a failure.');
    }

    public function test_no_credential_or_text_a_failing_caller_sent_is_in_an_event_a_log_line_or_an_answer(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::PublicReading), 2);
        $this->withServerVariables(['REMOTE_ADDR' => $this->ownAddress()]);
        $secret = 'sentSecret'.bin2hex(random_bytes(16));
        $this->script->answer = self::refusalOf(RefusalType::NotFound);

        $answers = [
            $this->callSample(RateLimitClass::PublicReading, ['word' => $secret], ['Authorization' => 'Bearer '.$secret]),
            $this->callSample(RateLimitClass::PublicReading, ['word' => $secret]),
            $this->callSample(RateLimitClass::PublicReading, ['word' => $secret]),
            $this->callSample(RateLimitClass::PublicReading, ['word' => $secret], ['Authorization' => 'Bearer '.$secret]),
        ];

        $this->assertSame(429, $answers[3]->getStatusCode());
        $this->assertSame(0, DB::table('security_events')->where('subject', 'like', '%'.$secret.'%')->count(), 'A sent secret is in the security events.');
        $this->assertSame(0, DB::table('log_entries')->where(static fn (Builder $query): Builder => $query->where('message', 'like', '%'.$secret.'%')->orWhere('context', 'like', '%'.$secret.'%'))->count(), 'A sent secret is in the stored log.');
        $this->assertFalse(str_contains((string) json_encode($log->entries(), JSON_PARTIAL_OUTPUT_ON_ERROR), $secret), 'A sent secret is in a log line.');
        foreach ($answers as $answer) {
            $this->assertFalse(str_contains((string) $answer->getContent().json_encode($answer->headers->all()), $secret), 'A sent secret is in an answer.');
        }
    }

    /**
     * Stop the clock at the start of a second, so the minute of a count is read whole.
     */
    private function stopTheClock(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $this->freezeTime();
    }

    /**
     * Call the failure sample of a class.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  array<string, mixed>  $body  The body.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    private function callSample(RateLimitClass $class, array $body, array $headers = []): TestResponse
    {
        $response = $this->postJson(FailureSamples::path($class), $body, $headers);
        $this->app->forgetInstance(FailureSampleRequest::class);

        return $response;
    }

    /**
     * One failed call of a class: a refusal of the rule type.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  array<string, string>  $headers  Headers to send.
     */
    private function failOnce(RateLimitClass $class, array $headers = []): void
    {
        $this->script->answer = self::refusalOf(RefusalType::Rule);
        $this->callSample($class, ['word' => 'wrong'], $headers)->assertStatus(422);
        $this->script->answer = null;
    }

    /**
     * One call of a class that succeeds.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  array<string, string>  $headers  Headers to send.
     */
    private function succeedOnce(RateLimitClass $class, array $headers = []): void
    {
        $this->script->answer = null;
        $this->callSample($class, ['word' => 'right'], $headers)->assertStatus(200);
    }

    /**
     * One call of a class held by its failures, with the seconds to wait it is answered.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $wait  The seconds of `Retry-After`.
     * @param  array<string, string>  $headers  Headers to send.
     */
    private function heldOnce(RateLimitClass $class, string $wait, array $headers = []): void
    {
        $this->script->answer = null;
        $held = $this->callSample($class, ['word' => 'right'], $headers);
        $held->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame($wait, $held->headers->get('Retry-After'));
    }

    /**
     * A refusal of a type, of a code the sample declares or the layer gives.
     *
     * @param  RefusalType  $type  The type.
     */
    private static function refusalOf(RefusalType $type): Refusal
    {
        $code = match ($type) {
            RefusalType::Malformed => RefusalCode::Malformed,
            RefusalType::TooLarge => RefusalCode::RequestTooLarge,
            RefusalType::NoCredential => RefusalCode::NoCredential,
            RefusalType::Forbidden => RefusalCode::PermissionMissing,
            RefusalType::NotFound => RefusalCode::NotFound,
            RefusalType::Conflict => RefusalCode::LastSystemAdmin,
            RefusalType::PreconditionRequired => RefusalCode::IfMatchNeeded,
            RefusalType::PreconditionFailed => RefusalCode::ChangedSinceRead,
            RefusalType::Rule => RefusalCode::InChargeElsewhere,
            RefusalType::RateLimited => RefusalCode::OverLimit,
            RefusalType::Unexpected => RefusalCode::Unexpected,
            RefusalType::Unavailable => RefusalCode::Unavailable,
        };

        return new Refusal($code, 'No.', 'Refused on purpose.');
    }

    /**
     * How many calls of a class the limiter holds against an address now, read by the key the limiter
     * keeps them under.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $address  The address.
     */
    private function callsCounted(RateLimitClass $class, string $address): int
    {
        return (int) $this->app->make(RateLimiter::class)->attempts('rateLimit:'.$class->value.':address:'.hash('sha256', $address));
    }

    /**
     * How many statements the limiter's store, the cache table, is sent while some work is done.
     *
     * @param  \Closure(): void  $work  The work.
     */
    private function cacheStatementsOf(\Closure $work): int
    {
        /** @var \ArrayObject<int, string> $seen */
        $seen = new \ArrayObject;
        DB::listen(static function (QueryExecuted $query) use ($seen): void {
            if (str_contains($query->sql, '"cache"')) {
                $seen->append($query->sql);
            }
        });
        $work();
        $made = $seen->count();
        // The listener stays for the rest of the test, so what it saw is set aside for a later count.
        $seen->exchangeArray([]);

        return $made;
    }

    /**
     * How many failures of the public reading class the limiter holds against an address now, read by the
     * key the limiter keeps them under.
     *
     * @param  string  $address  The address.
     */
    private function failuresCounted(string $address): int
    {
        $key = 'rateLimit:'.RateLimitClass::PublicReading->value.'Failures:address:'.hash('sha256', $address).':'.intdiv(now()->getTimestamp(), 60);

        return (int) $this->app->make(CacheFactory::class)->store(is_string($store = config('cache.limiter')) ? $store : null)->get($key, 0);
    }

    /**
     * How many calls of a class over a limit the security events count against an address.
     *
     * @param  RateLimitClass  $class  The class.
     * @param  string  $address  The address.
     */
    private function overLimitRows(RateLimitClass $class, string $address): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::OverLimit->value)
            ->where('rate_limit_class', $class->value)->where('counted_by', 'address')->where('subject', $address)->sum('count');
    }

    /**
     * How many times an address reached a failure limit, as the security events count it.
     *
     * @param  string  $address  The address.
     */
    private function reachedEvents(string $address): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::FailureLimitReached->value)->where('subject', $address)->sum('count');
    }
}
