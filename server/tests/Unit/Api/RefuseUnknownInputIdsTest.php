<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Middleware\RefuseUnknownInputIds;
use App\Http\Middleware\ResolveInputIds;
use App\Services\Database\CommitBeforeCallOut;
use App\Services\Integrations\PluginGuard;
use App\Support\Api\InputRecords;
use App\Support\Api\RefusalResponse;
use App\Support\Database\TransactionTry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Tests\TestCase;

/**
 * An id of none of a field the step that resolves the input's ids only looks for is refused by the operation where
 * it takes the record, and a call with one never ends in success nor calls out (docs/design.md SEC-10, API-1): the
 * step that holds it lets the operation's own refusal stand, answers the held refusal in place of a success, which the
 * transaction step then rolls back as it rolls back every refusal, and refuses a plugin's call and a commit before a
 * call out while the operation runs.
 */
final class RefuseUnknownInputIdsTest extends TestCase
{
    public function test_a_success_with_an_id_of_none_is_answered_the_held_refusal(): void
    {
        $response = $this->handle(static fn (): SymfonyResponse => new Response('', 201));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('unknownReference', json_decode((string) $response->getContent(), true)['error']['code']);
        $this->assertArrayHasKey('itemId', json_decode((string) $response->getContent(), true)['error']['fields']);
    }

    public function test_the_operations_own_refusal_stands(): void
    {
        $own = new RefusalResponse(new Refusal(RefusalCode::InvalidArgument, 'Only a scanned code can open a door.', 'A start names no person.'));

        $this->assertSame($own, $this->handle(static fn (): SymfonyResponse => $own));
    }

    public function test_no_plugin_is_called_and_nothing_is_committed_while_the_operation_runs_and_both_are_let_again_after(): void
    {
        $tries = $this->app->make(TransactionTry::class);
        $refused = [];
        // The plugin is never reached, so an empty one stands for any.
        $this->handle(function () use (&$refused): SymfonyResponse {
            foreach ([
                'plugin' => fn (): mixed => $this->app->make(PluginGuard::class)->call((new \ReflectionClass(InstalledPlugin::class))->newInstanceWithoutConstructor(), 'payment.charge', static fn (): bool => true, static fn (): bool => true),
                'commit' => function (): void {
                    $this->app->make(CommitBeforeCallOut::class)->commit();
                },
            ] as $name => $callOut) {
                try {
                    $callOut();
                } catch (\LogicException $thrown) {
                    $refused[$name] = $thrown->getMessage();
                }
            }

            return new Response('', 200);
        });

        $this->assertSame(['plugin', 'commit'], array_keys($refused));
        $this->assertStringContainsString('id of none', $refused['plugin']);
        $tries->assertMayCallOut();
    }

    public function test_a_call_with_no_id_of_none_goes_on_untouched(): void
    {
        $request = Request::create('/api/v1/items', 'POST');
        (new InputRecords([]))->keepOn($request);
        $ok = new Response('', 201);

        $this->assertSame($ok, $this->app->make(RefuseUnknownInputIds::class)->handle($request, static fn (): SymfonyResponse => $ok));
    }

    /**
     * Run the step over an operation, for a call whose `itemId` names nothing.
     *
     * @param  \Closure(Request): SymfonyResponse  $operation  The operation.
     */
    private function handle(\Closure $operation): SymfonyResponse
    {
        $request = Request::create('/api/v1/items', 'POST');
        (new InputRecords([], ResolveInputIds::unknown('itemId')))->keepOn($request);

        return $this->app->make(RefuseUnknownInputIds::class)->handle($request, $operation);
    }
}
