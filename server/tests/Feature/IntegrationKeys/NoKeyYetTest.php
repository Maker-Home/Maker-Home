<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Middleware\NoKeyYet;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\KeyCensus;

/**
 * Every operation of the census that does not yet serve a key alone (docs/design.md PRM-14, API-22; see
 * {@see KeyCensus}) answers a key alone that holds its permission `noCredential`, in the words a person reads,
 * and never a failure, before its path's records or its input are read, and writes nothing. The operations are
 * read from the census's table, so a row taken out is a call no longer made here. While the table holds
 * none, the step is given by hand, first, to one operation a key holds the permission of, so the step itself
 * is still proved.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class NoKeyYetTest extends IntegrationKeysTestCase
{
    public function test_a_key_alone_holding_each_operations_permission_is_answered_no_credential_and_nothing_is_written(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $notYetServed = KeyCensus::notYetServed();
        $byHand = $notYetServed === [] ? ['approvePersonEarning'] : [];
        $routes = [];
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            $operationId = $operations->isOperation($route) ? $operations->operationId($route) : null;
            if ($operationId !== null && in_array($operationId, $byHand, true)) {
                $route->setAction([...$route->getAction(), 'middleware' => [NoKeyYet::class, ...(array) $route->getAction('middleware')]]);
                $route->computedMiddleware = null;
            }
            if ($operationId !== null && in_array($operationId, [...$notYetServed, ...$byHand], true)) {
                $routes[$operationId] = $route;
            }
        }
        $this->assertSame([...$notYetServed, ...$byHand], array_values(array_filter([...$notYetServed, ...$byHand], static fn (string $operationId): bool => isset($routes[$operationId]))), 'Every row names an operation the server serves.');
        $permissions = array_values(array_unique(array_map(static fn (Route $route): string => (string) $operations->read($route)->permission?->value, $routes)));
        $maker = $this->admin([Permission::SystemGlobalAdmin]);
        $key = $this->withKey($this->makeKey($maker['headers'], $permissions, ['expiresAt' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z')])['key']);
        $written = DB::table('audit_entries')->count();

        foreach ($routes as $operationId => $route) {
            $path = '/'.preg_replace_callback('/\{(\w+)\}/', fn (array $parameter): string => str_ends_with($parameter[1], 'Id') ? $this->ids->next()->value : 'sample', $route->uri());
            $method = $route->methods()[0];
            // Each call a minute on, so no limit counted over the calls answers before the step does.
            $this->travel(1)->minutes();

            $response = $this->callOperation($method, $path, in_array($method, ['GET', 'DELETE'], true) ? null : [], $key);

            $this->assertSame([401, 'noCredential', 'A key can\'t do this yet. Sign in as a person to do it.'], [$response->status(), $response->json('error.code'), $response->json('error.message')], $operationId);
        }
        $this->assertSame($written, DB::table('audit_entries')->count(), 'Nothing is written.');
    }
}
