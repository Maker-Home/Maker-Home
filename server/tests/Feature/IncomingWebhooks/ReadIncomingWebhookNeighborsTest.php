<?php

declare(strict_types=1);

namespace Tests\Feature\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Hooks\ReadIncomingWebhookNeighborsRequest;
use App\Services\SignIn\SigningKeys;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeActorContext;
use Tests\Support\Hooks\StepsThroughHookLists;
use Tests\Support\Integrations\ScriptedPlugin;

/**
 * readIncomingWebhookNeighbors (ADM-1, OPS-13, INT-9): a call's place in the log of incoming
 * webhooks, the newest first, as reading the log gives it under the same filters, on the real permission
 * function. The calls on either side are those beside it on the log's own pages, with its place and the log's
 * total, each named by when it arrived and by nothing of its body or its headers; one the filters leave out
 * keeps its place between those they keep and is not in the list, and a plugin id that names no plugin keeps
 * nothing; every caller the log answers steps through it, a personal token and an integration key as a person
 * holding the permission does; every caller the log refuses, one without a recent reauthentication among them,
 * is refused here in the same words and counted the same; and the call is refused for an id that names no call,
 * as reading one is, and for a field of a page.
 */
final class ReadIncomingWebhookNeighborsTest extends IncomingWebhooksTestCase
{
    use StepsThroughHookLists;

    private const string LIST = '/api/v1/incomingWebhooks';

    /**
     * The real caller and permission function in place of the part's fakes, which name callers by token.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->app->forgetInstance(CallerIdentifier::class);
        $this->app->forgetInstance(Authorizer::class);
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
        $this->app->forgetInstance(ReadIncomingWebhookNeighborsRequest::class);

        return $response;
    }

    public function test_the_calls_on_either_side_are_those_beside_it_on_the_logs_own_pages_under_the_same_filters(): void
    {
        $viewer = $this->holding([Permission::SystemIncomingWebhookView])['headers'];
        $plugin = $this->receiver();
        $this->signed($plugin, ['record' => 'r1', 'id' => 'first'])->assertStatus(204);
        $this->sendCall($plugin->id, '{"record":"r1","id":"forged"}', [ScriptedPlugin::SIGNATURE => 'wrong'])->assertStatus(401);
        $this->signed($plugin, ['record' => 'r2', 'id' => 'last'])->assertStatus(204);
        $mine = 'pluginId='.$plugin->id->value;
        [$last, $refused, $first] = $this->assertStepsAsListed(self::LIST, [], $viewer, $mine, 'one plugin');

        $this->assertStepsAsListed(self::LIST, [$first, $refused, $last], $viewer, $mine, 'one plugin');
        $this->assertStepsAsListed(self::LIST, [$first, $refused, $last], $viewer, '', 'every plugin');
        $kept = $this->assertStepsAsListed(self::LIST, [$first, $last], $viewer, $mine.'&state=waiting', 'one plugin and one state');

        $this->assertSame([$last, $first], $kept, 'The newest first, the filter leaving the refused call out.');
        $out = $this->placeIn(self::LIST, $refused, $viewer, $mine.'&state=waiting')->assertStatus(200);
        $this->assertSame([$last, $first, null, false], [$out->json('previous.id'), $out->json('next.id'), $out->json('place'), $out->json('inList')], 'One the filter leaves out keeps its place between those it keeps.');
        $middle = $this->placeIn(self::LIST, $refused, $viewer, $mine)->assertStatus(200);
        $listed = (array) $this->callOperation('GET', self::LIST.'?'.$mine, headers: $viewer)->json('items');
        $this->assertSame([$listed[0]['receivedAt'], $listed[2]['receivedAt']], [$middle->json('previous.name'), $middle->json('next.name')], 'A neighbor is named by when it arrived, as the log gives it.');
        $this->assertSame(['id', 'etag', 'name'], array_keys((array) $middle->json('previous')), 'A neighbor carries its id, its tag and its name, and nothing else.');
        $this->assertStringNotContainsString('first', (string) $middle->getContent(), 'Nothing of a body is in the answer.');
        $this->placeIn(self::LIST, $refused, $viewer, 'pluginId='.$this->ids->next()->value)->assertStatus(200)
            ->assertJsonPath('previous', null)->assertJsonPath('next', null)->assertJsonPath('totalSize', 0)->assertJsonPath('inList', false);
    }
}
