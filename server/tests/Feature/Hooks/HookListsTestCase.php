<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Contracts\ActorContext;
use App\Contracts\HookAnnouncer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\HookName;
use App\Http\Requests\Hooks\ListWebhookDeliveriesRequest;
use App\Http\Requests\Hooks\ListWebhookSubscriptionsRequest;
use App\Http\Requests\Hooks\ReadWebhookDeliveryNeighborsRequest;
use App\Http\Requests\Hooks\ReadWebhookSubscriptionNeighborsRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\Hooks\WebhookSubscription;
use App\Services\Hooks\HookFanOut;
use App\Services\Hooks\WebhookSubscriptions;
use App\Services\SignIn\SigningKeys;
use App\Support\Hooks\HookQueue;
use App\Support\PublicIdGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\StepsThroughHookLists;

/**
 * The base of the tests of the reads of a place in the outgoing webhooks' two lists (docs/design.md ADM-1,
 * INT-8): callers on the real permission function, reauthentications given unless a test says otherwise,
 * queues of each test's own so no worker sends what it makes, and subscriptions and deliveries made through
 * the hooks part's own services, the newest of their lists.
 */
abstract class HookListsTestCase extends ApiTestCase
{
    use StepsThroughHookLists;

    protected ScriptedReauthentications $reauthentications;

    protected PublicIdGenerator $ids;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $queue = 'test-'.$this->ids->next()->value;
        $this->app->instance(HookQueue::class, new HookQueue($queue, $queue.'-deliveries'));
        $this->app->forgetInstance(HookAnnouncer::class);
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
    }

    /**
     * Call an operation, each call as a request of its own: Passport keeps what it found for the rest of a
     * request, and the input step would hand the next call the form request it bound.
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
        Once::flush();
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, ListWebhookSubscriptionsRequest::class, ReadWebhookSubscriptionNeighborsRequest::class, ListWebhookDeliveriesRequest::class, ReadWebhookDeliveryNeighborsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A subscription of this test's own, made through the service as the operation makes it.
     *
     * @param  list<HookName>  $hooks  The hooks it chooses.
     * @param  bool  $carriesPersonalData  Whether it carries personal data.
     */
    protected function subscription(array $hooks, bool $carriesPersonalData = false): WebhookSubscription
    {
        $address = 'https://listener.example.org/hooks/'.$this->ids->next()->value;

        return DB::transaction(fn (): WebhookSubscription => $this->app->make(WebhookSubscriptions::class)->add($address, $hooks, $carriesPersonalData)->subscription);
    }

    /**
     * Announce a hook about a new person in a committed change and fan it out, so each subscription that
     * chose it has a delivery waiting.
     *
     * @param  HookName  $hook  The hook, one about a person.
     */
    protected function announced(HookName $hook): void
    {
        $personId = $this->ids->next()->value;
        DB::transaction(function () use ($hook, $personId): void {
            $this->app->make(HookAnnouncer::class)->announce($hook, ['personId' => $personId]);
        });
        $this->app->make(HookFanOut::class)->fanOut((string) DB::table('hook_outbox')->whereJsonContains('ids->personId', $personId)->value('public_id'));
    }
}
