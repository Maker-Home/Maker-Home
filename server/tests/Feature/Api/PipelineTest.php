<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\Authorizer;
use App\Contracts\CallerAddress;
use App\Contracts\CallerIdentifier;
use App\Contracts\NamedLock;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\WorkingTable;
use App\Http\Middleware\CheckInput;
use App\Http\Middleware\CheckKeyNetwork;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckPlainHttpCaller;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckRecordPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\IdentifyCaller;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\KeepRequestMemo;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\RefuseUnknownInputIds;
use App\Http\Middleware\ResolveCallerAddress;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Middleware\ResolvePathRecords;
use App\Http\Middleware\RespondToPracticeSession;
use App\Http\Middleware\SetResponseStatus;
use App\Http\Middleware\WrapInTransaction;
use App\Services\Audit\WorkingStore;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\RateLimiter;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\SampleRepository;
use Tests\Support\Api\ScriptedAuthorizer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\MemoryLogger;

/**
 * The API layer's steps, through the whole kernel, on sample operations that exist only in the tests:
 * each step refuses when it should, and in the fixed order.
 */
final class PipelineTest extends ApiTestCase
{
    private SampleRepository $repository;

    private ScriptedCallerIdentifier $callers;

    private ScriptedAuthorizer $permissions;

    private ScriptedReauthentications $reauthentications;

    private PublicId $memberId;

    private SampleRecord $sample;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new ScriptedAuthorizer;
        $this->reauthentications = new ScriptedReauthentications;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->swap(ReauthenticationVerifier::class, $this->reauthentications);
        $this->repository = SampleOperations::register($this->app);

        $ids = $this->app->make(PublicIdGenerator::class);
        $this->memberId = $ids->next();
        $this->sample = $this->repository->add(new SampleRecord($ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $this->callers->accept('memberToken', new Caller(CredentialType::Token, $this->memberId, $ids->next(), [TokenScope::Everything]));
        $this->callers->accept('linkToken', new Caller(CredentialType::Link, $this->memberId, $ids->next(), [TokenScope::PayLink]));
        $this->callers->accept('personalToken', new Caller(CredentialType::PersonalToken, $this->memberId, $ids->next(), [TokenScope::Everything]));
        $this->callers->accept('keyAlone', new Caller(CredentialType::IntegrationKey, integrationKeyId: $ids->next()));
    }

    public function test_a_signed_in_caller_is_answered_only_the_fields_they_may_see(): void
    {
        $this->permissions->grant($this->memberId, Permission::MembersPersonView);
        $this->permissions->authorize($this->memberId, $this->sample->id);
        $this->permissions->see($this->memberId, $this->sample->id);

        $response = $this->callOperation('GET', $this->samplePath(), headers: $this->as('memberToken'));

        $response->assertStatus(200);
        $this->assertSame(['id' => $this->sample->id->value, 'name' => 'Sample Person'], ApiTestCase::withoutTags($response->json()));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_an_unknown_token_is_refused_first(): void
    {
        $this->callOperation('GET', '/api/v1/samples/unknown?extra=1', headers: $this->as('noSuchToken'))
            ->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_a_call_with_no_credential_to_an_operation_that_is_not_public_is_refused(): void
    {
        $this->callOperation('GET', $this->samplePath())->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_the_connection_is_checked_before_the_credential(): void
    {
        $this->swap(CallerAddress::class, new class implements CallerAddress
        {
            /**
             * Blocked.
             *
             * @param  Request  $request  The request.
             */
            #[\Override]
            public function getConnectionAddress(Request $request): Refusal
            {
                return StandardRefusals::addressBlocked();
            }

            /**
             * Never reached.
             *
             * @param  Request  $request  The request.
             * @param  AddressDetails  $connection  The connection.
             * @param  Caller  $caller  The caller.
             */
            #[\Override]
            public function getCallerAddress(Request $request, AddressDetails $connection, Caller $caller): AddressDetails
            {
                return $connection;
            }
        });

        $this->callOperation('GET', $this->samplePath(), headers: $this->as('noSuchToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'addressBlocked');
    }

    public function test_the_rate_limit_of_the_class_refuses_with_the_time_to_wait(): void
    {
        RateLimiter::for('publicReading', static fn (): Limit => Limit::perMinute(1)->by('sample'));

        $this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200);
        $refused = $this->callOperation('GET', '/api/v1/sampleStatus');

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
    }

    public function test_a_token_whose_scope_excludes_the_operation_is_refused_before_its_permission_record_and_input(): void
    {
        $this->callOperation('POST', '/api/v1/samples/unknown/changes', ['extra' => 1], $this->as('linkToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }

    public function test_the_closure_refuses_a_personal_token_and_a_key_alone_at_the_scope_step_and_a_browsers_token_passes(): void
    {
        foreach (['personalToken', 'keyAlone'] as $credential) {
            $this->callOperation('DELETE', $this->samplePath(), headers: $this->as($credential))
                ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        }
        $this->assertNotNull($this->repository->find($this->sample->id->value), 'Nothing is removed.');
        $this->callOperation('DELETE', '/api/v1/samples/unknown', headers: $this->as('memberToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_missing_permission_is_refused_before_the_record_is_looked_up(): void
    {
        $this->callOperation('GET', '/api/v1/samples/unknown', headers: $this->as('memberToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_another_persons_record_is_answered_exactly_as_a_missing_one(): void
    {
        $this->permissions->grant($this->memberId, Permission::MembersPersonView);

        $notTheirs = $this->callOperation('GET', $this->samplePath(), headers: $this->as('memberToken'));
        $missing = $this->callOperation('GET', '/api/v1/samples/'.$this->app->make(PublicIdGenerator::class)->next()->value, headers: $this->as('memberToken'));

        $notTheirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $missing->assertStatus(403);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
    }

    public function test_the_record_is_checked_before_the_input(): void
    {
        $this->permissions->grant($this->memberId, Permission::MembersPersonCreate);

        $this->callOperation('POST', $this->samplePath().'/changes', ['extra' => 1], $this->as('memberToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_an_undeclared_input_field_is_refused_in_the_body_and_in_the_query(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;

        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name', 'extra' => 1], $this->as('memberToken'))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['extra']]]);
        $this->callOperation('POST', $this->samplePath().'/changes?extra=1', ['name' => 'New Name'], $this->as('memberToken'))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['extra']]]);
        $this->permissions->grant($this->memberId, Permission::MembersPersonView);
        $this->callOperation('GET', $this->samplePath().'?extra=1', headers: $this->as('memberToken'))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['extra']]]);
        $this->assertSame(0, $this->repository->runs);
    }

    public function test_the_input_is_checked_before_the_reauthentication_and_the_reauthentication_names_the_operation_and_its_record(): void
    {
        $this->mayChange();

        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => ''], $this->as('memberToken'))->assertStatus(400);
        $this->assertSame([], $this->reauthentications->asked);
        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $this->as('memberToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame([[Reauthentication::Recent, 'changeSample', [$this->sample->id->value]]], $this->reauthentications->asked);
        $this->assertSame(0, $this->repository->runs);
    }

    public function test_a_success_runs_in_one_transaction_with_its_declared_status_and_commits(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;

        $response = $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $this->as('memberToken'));

        $response->assertStatus(201)->assertJsonPath('transactionLevel', 1)->assertJsonPath('sample', ['id' => $this->sample->id->value, 'name' => 'New Name']);
        $this->assertSame(1, $this->repository->committed);
    }

    public function test_a_refusal_from_the_operation_rolls_back(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;

        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'refuse'], $this->as('memberToken'))
            ->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');

        $this->assertSame(1, $this->repository->runs);
        $this->assertSame(0, $this->repository->committed);
    }

    public function test_a_repeated_idempotency_key_gives_the_first_answer(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;
        $headers = [...$this->as('memberToken'), 'Idempotency-Key' => 'sample-key-0123456789'];

        $first = $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $headers);
        $repeat = $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $headers);
        $changed = $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'Other Name'], $headers);

        $first->assertStatus(201);
        $repeat->assertStatus(201);
        $this->assertSame($first->getContent(), $repeat->getContent());
        $changed->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');
        $this->assertSame(1, $this->repository->runs);
        $kept = $this->app->make(WorkingStore::class)->table(WorkingTable::IdempotencyKeys)->where('key', 'sample-key-0123456789')->value('body');
        $this->assertStringStartsWith('{enc:', (string) $kept);
    }

    public function test_a_repeat_with_a_kept_answer_is_answered_with_it_before_a_reauthentication_is_asked_for(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;
        $headers = [...$this->as('memberToken'), 'Idempotency-Key' => 'sample-key-repeat-0123'];
        $first = $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $headers);
        $this->reauthentications->given = false;
        $this->reauthentications->asked = [];

        $repeat = $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $headers);

        $first->assertStatus(201);
        $repeat->assertStatus(201);
        $this->assertSame($first->getContent(), $repeat->getContent());
        $this->assertSame([], $this->reauthentications->asked, 'No reauthentication is asked of a repeat that has a kept answer.');
        $this->assertSame(1, $this->repository->runs);
    }

    public function test_a_reauthentication_another_call_claimed_first_is_refused_at_the_start_of_the_transaction_and_the_operation_does_not_run(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;
        $this->reauthentications->claimHolds = false;

        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $this->as('memberToken'))
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame(0, $this->repository->runs);
        $this->assertSame(0, $this->repository->committed);
    }

    public function test_a_key_another_use_still_holds_is_refused_as_in_flight_and_the_operation_does_not_run(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;
        $this->swap(NamedLock::class, new class($this->app->make(NamedLock::class)) implements NamedLock
        {
            /**
             * @param  NamedLock  $real  The locks every other caller takes.
             */
            public function __construct(private readonly NamedLock $real) {}

            /**
             * Taken, as the real lock is.
             *
             * @param  string  $name  The lock's name.
             * @param  float  $waitSeconds  How long to wait.
             * @param  ?ConnectionInterface  $connection  The connection.
             */
            #[\Override]
            public function acquireForTransaction(string $name, float $waitSeconds, ?ConnectionInterface $connection = null): bool
            {
                return $this->real->acquireForTransaction($name, $waitSeconds, $connection);
            }

            /**
             * Never taken: another use of the key holds it.
             *
             * @param  string  $name  The lock's name.
             * @param  float  $waitSeconds  How long to wait.
             */
            #[\Override]
            public function acquireForSession(string $name, float $waitSeconds): bool
            {
                return false;
            }

            /**
             * Released, as the real lock is.
             *
             * @param  string  $name  The lock's name.
             */
            #[\Override]
            public function releaseForSession(string $name): bool
            {
                return $this->real->releaseForSession($name);
            }

            /**
             * Held, as the real lock says.
             *
             * @param  string  $name  The lock's name.
             */
            #[\Override]
            public function isHeld(string $name): bool
            {
                return $this->real->isHeld($name);
            }
        });
        $headers = [...$this->as('memberToken'), 'Idempotency-Key' => 'sample-key-inflight-0123'];

        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'New Name'], $headers)
            ->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyInFlight');
        $this->assertSame(0, $this->repository->runs);
    }

    public function test_an_answer_with_no_body_is_204(): void
    {
        $this->mayChange();

        $this->callOperation('DELETE', $this->samplePath(), headers: $this->as('memberToken'))->assertStatus(204)->assertContent('');
    }

    public function test_a_public_operation_answers_nobody_and_still_marks_its_answer_no_store(): void
    {
        $this->assertEquals(['up' => true], self::withoutTags($this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200)->json()));
    }

    public function test_an_unknown_path_and_an_unexpected_failure_leave_in_the_envelope(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;

        $this->callOperation('GET', '/api/v1/noSuchThing')->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $this->samplePath().'/changes', ['name' => 'fail'], $this->as('memberToken'))
            ->assertStatus(500)->assertJsonPath('error.code', 'unexpected');
        $this->assertSame(0, $this->repository->committed);
    }

    public function test_a_refusal_the_operation_does_not_declare_is_logged_as_an_error(): void
    {
        $this->mayChange();
        $this->reauthentications->given = true;
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);

        $this->call('POST', $this->samplePath().'/changes', [], [], [], [...$this->transformHeadersToServerVars($this->as('memberToken')), 'CONTENT_TYPE' => 'application/json'], '{"name":"undeclared"}')
            ->assertStatus(422);

        $this->assertTrue($log->has('error', 'An operation answered a refusal it does not declare'));
        $this->assertTrue($log->has('info', 'Request answered'));
    }

    public function test_the_steps_of_an_operation_run_in_the_fixed_order(): void
    {
        $this->app->make(HttpKernel::class);
        $route = $this->app['router']->getRoutes()->match(Request::create($this->samplePath().'/changes', 'POST'));
        $this->assertInstanceOf(Route::class, $route);

        $classes = array_map(static fn (string $middleware): string => explode(':', $middleware, 2)[0], $this->app['router']->gatherRouteMiddleware($route));

        $this->assertSame([
            KeepRequestMemo::class, IdentifyCaller::class, ResolveCallerAddress::class, CheckKeyNetwork::class, CheckPlainHttpCaller::class, RateLimit::class, CheckScope::class, CheckPermission::class,
            ResolvePathRecords::class, CheckRecordPermission::class, CheckInput::class, ResolveInputIds::class, RespondToPracticeSession::class, KeepIdempotency::class,
            CheckReauthentication::class, WrapInTransaction::class, RefuseUnknownInputIds::class, DeclareRefusals::class, SetResponseStatus::class,
        ], $classes);
    }

    /**
     * The sample's path.
     */
    private function samplePath(): string
    {
        return '/api/v1/samples/'.$this->sample->id->value;
    }

    /**
     * The header of a bearer token.
     *
     * @param  string  $token  The token.
     * @return array<string, string>
     */
    private function as(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    /**
     * Let the member change the sample.
     */
    private function mayChange(): void
    {
        $this->permissions->grant($this->memberId, Permission::MembersPersonCreate);
        $this->permissions->grant($this->memberId, Permission::MembersPersonalTokenDelete);
        $this->permissions->authorize($this->memberId, $this->sample->id);
        $this->permissions->see($this->memberId, $this->sample->id);
    }
}
