<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\Hooks\HostResolver;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Requests\Hooks\AddWebhookSubscriptionRequest;
use App\Http\Requests\Hooks\ChangeWebhookSubscriptionRequest;
use App\Http\Requests\Hooks\ListWebhookDeliveriesRequest;
use App\Http\Requests\Hooks\ListWebhookSubscriptionsRequest;
use App\Http\Requests\PagedListRequest;
use App\Support\Api\Caller;
use App\Support\Hooks\HookQueue;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\FixedHostResolver;

/**
 * The base of the hooks part's integration tests: callers named by bearer token, the part's own
 * permission fake, reauthentications given, queues of each test's own (one for fan-outs and listeners, one for
 * deliveries), so its worker takes only its own jobs, host names resolved as the test says, with `listener.example.org` and `other.example.org`
 * pointing at public addresses, and Laravel's HTTP client faked, so no call leaves the process.
 *
 * Subscriptions other tests made still hold and still choose their hooks, so a hook a test announces is
 * also delivered to them: each test subscribes addresses of its own and reads only what reached those.
 */
abstract class HooksTestCase extends ApiTestCase
{
    /** An address of this test's own, on a host that resolves to a public address. */
    protected string $listener;

    /** Another address of this test's own, on another such host. */
    protected string $otherListener;

    protected ScriptedCallerIdentifier $callers;

    protected HooksPermissions $permissions;

    protected ScriptedReauthentications $reauthentications;

    protected FixedHostResolver $resolver;

    protected PublicIdGenerator $ids;

    protected string $queue;

    /** This test's own queue of webhook deliveries. */
    protected string $deliveryQueue;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new HooksPermissions;
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->resolver = new FixedHostResolver(['listener.example.org' => ['93.184.215.14'], 'other.example.org' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c']]);
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->app->instance(HostResolver::class, $this->resolver);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->queue = 'test-'.$this->ids->next()->value;
        $this->deliveryQueue = $this->queue.'-deliveries';
        $this->app->instance(HookQueue::class, new HookQueue($this->queue, $this->deliveryQueue));
        // The first test of a run migrates its database, and a commit there can build the announcer on the default queue.
        $this->app->forgetInstance(HookAnnouncer::class);
        $this->listener = 'https://listener.example.org/hooks/'.$this->ids->next()->value;
        $this->otherListener = 'https://other.example.org/receive/'.$this->ids->next()->value;
        Http::fake();
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound, which
     * the API layer's input step would otherwise hand to the next call within this one application.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, ListWebhookSubscriptionsRequest::class, AddWebhookSubscriptionRequest::class, ChangeWebhookSubscriptionRequest::class, ListWebhookDeliveriesRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in with a token of the given scope, holding the permissions given; the token is the
     * person's id.
     *
     * @param  list<Permission>  $permissions  What the person holds.
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(array $permissions = [], TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->ids->next();
        $credential = $scope === TokenScope::PersonalToken ? CredentialType::PersonalToken : CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        foreach ($permissions as $permission) {
            $this->permissions->hold($personId, $permission);
        }

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * Subscribe an address through the operation, as a person who may manage subscriptions and reaches
     * the subscription made, and work the jobs its announcement left.
     *
     * @param  PublicId  $adminId  The person, who holds the permission to manage subscriptions.
     * @param  array<string, string>  $as  Their header.
     * @param  list<HookName>  $hooks  The hooks it chooses.
     * @param  bool  $carriesPersonalData  Whether it carries personal data; the person is then given the
     *                                     permission to export it.
     * @param  ?string  $address  The address; this test's own listener when null.
     * @return array{0: string, 1: string} The subscription's id and its signing secret.
     */
    protected function subscribe(PublicId $adminId, array $as, array $hooks, bool $carriesPersonalData = false, ?string $address = null): array
    {
        if ($carriesPersonalData) {
            $this->permissions->hold($adminId, Permission::ReportsPersonalDataExport);
        }
        $response = $this->callOperation('POST', '/api/v1/webhookSubscriptions', [
            'address' => $address ?? $this->listener,
            'hooks' => array_map(static fn (HookName $hook): string => $hook->value, $hooks),
            'carriesPersonalData' => $carriesPersonalData,
        ], $as)->assertStatus(201);
        $id = (string) $response->json('webhookSubscription.id');
        $this->permissions->reach($adminId, $id);
        // Making it is announced; its jobs are worked now, so the test's own hooks are the only work waiting.
        $this->workAll();

        return [$id, (string) $response->json('signingSecret')];
    }

    /**
     * Announce a hook in a committed change, as a person acting through a request.
     *
     * @param  HookName  $hook  The hook.
     * @param  array<string, string|int|bool|null>  $about  What it is about.
     * @param  ?string  $personId  Who acts; a new person when null.
     * @param  list<string>  $changedFields  The fields the hook says changed.
     * @return string The hook's public id.
     */
    protected function announce(HookName $hook, array $about, ?string $personId = null, array $changedFields = []): string
    {
        $requestId = $this->ids->next()->value;
        $actor = FakeActorContext::person($personId ?? $this->ids->next()->value, $requestId);
        $this->app->make(ActorContext::class)->actingAs($actor, fn (): bool => DB::transaction(function () use ($hook, $about, $changedFields): bool {
            $this->app->make(HookAnnouncer::class)->announce($hook, $about, $changedFields);

            return true;
        }));

        return (string) DB::table('hook_outbox')->where('request_id', $requestId)->value('public_id');
    }

    /**
     * Let a worker take one job from this test's queues, as the two worker containers do between them.
     */
    protected function work(): void
    {
        [$exitCode, $output] = $this->runCommand('queue:work', ['--queue' => $this->queue.','.$this->deliveryQueue, '--once' => true, '--sleep' => 0, '--tries' => 0]);
        $this->assertSame(0, $exitCode, $output);
    }

    /**
     * Let a worker take every job of this test's queue that is due now, until none is.
     *
     * @return int How many it took.
     */
    protected function workAll(): int
    {
        $taken = 0;
        while ($this->due() > 0) {
            $this->work();
            $taken++;
            $this->assertLessThan(100, $taken, 'The queue drains.');
        }

        return $taken;
    }

    /**
     * The jobs of this test's queues of one class.
     *
     * @param  class-string  $job  The job's class.
     * @return list<object{id: int, attempts: int, available_at: int, payload: string}>
     */
    protected function jobsOf(string $job): array
    {
        /** @var list<object{id: int, attempts: int, available_at: int, payload: string}> */
        return array_values(DB::table('jobs')->whereIn('queue', [$this->queue, $this->deliveryQueue])->where('payload', 'like', '%"type":"'.QueuedJobFacts::typeOf($job).'"%')->orderBy('id')->get()->all());
    }

    /**
     * The job of this test's queue of deliveries that carries a delivery, if one waits.
     *
     * @param  string  $deliveryId  The delivery's public id.
     * @return ?object{id: int, attempts: int, available_at: int, payload: string}
     */
    protected function jobOfDelivery(string $deliveryId): ?object
    {
        /** @var ?object{id: int, attempts: int, available_at: int, payload: string} */
        return DB::table('jobs')->where('queue', $this->deliveryQueue)->where('payload', 'like', '%'.$deliveryId.'%')->first();
    }

    /**
     * The one delivery on a subscription of this test's own.
     *
     * @param  string  $subscriptionId  The subscription's public id.
     * @return ?object{id: int, public_id: string, state: string, attempts: int, last_status: ?int, next_attempt_at: ?string, last_attempt_at: ?string}
     */
    protected function deliveryRow(string $subscriptionId): ?object
    {
        /** @var ?object{id: int, public_id: string, state: string, attempts: int, last_status: ?int, next_attempt_at: ?string, last_attempt_at: ?string} */
        return DB::table('hook_deliveries')->whereIn('webhook_subscription_id', DB::table('webhook_subscriptions')->select('id')->where('public_id', $subscriptionId))->first();
    }

    /**
     * How many jobs of this test's queues are due now.
     */
    protected function due(): int
    {
        return DB::table('jobs')->whereIn('queue', [$this->queue, $this->deliveryQueue])->where('available_at', '<=', now()->getTimestamp())->whereNull('reserved_at')->count();
    }
}
