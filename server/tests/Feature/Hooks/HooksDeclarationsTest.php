<?php

declare(strict_types=1);

namespace Tests\Feature\Hooks;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each operation of the hooks tag that the hooks part builds declares on its route exactly what the
 * designed contract gives it (docs/design.md API-1, API-10): its method and path, its permission, its
 * rate limit class, its fresh proof, its scopes, the refusals it answers by its rules and the status of
 * its answer.
 */
final class HooksDeclarationsTest extends TestCase
{
    /**
     * The operations, by id, with the status of each success.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function operations(): array
    {
        return [
            'listWebhookSubscriptions' => ['listWebhookSubscriptions', 200],
            'addWebhookSubscription' => ['addWebhookSubscription', 201],
            'readWebhookSubscription' => ['readWebhookSubscription', 200],
            'changeWebhookSubscription' => ['changeWebhookSubscription', 200],
            'removeWebhookSubscription' => ['removeWebhookSubscription', 204],
            'listWebhookDeliveries' => ['listWebhookDeliveries', 200],
            'readWebhookDelivery' => ['readWebhookDelivery', 200],
            'replayWebhookDelivery' => ['replayWebhookDelivery', 202],
        ];
    }

    #[DataProvider('operations')]
    public function test_the_route_declares_what_the_designed_contract_gives(string $operationId, int $status): void
    {
        [$method, $path, $designed] = $this->designed($operationId);
        $route = $this->routeOf($operationId);
        $declared = $this->app->make(OperationDeclarations::class)->read($route);

        $this->assertSame($method, $declared->method);
        $this->assertSame(ltrim($path, '/'), $declared->path);
        $this->assertSame($designed['x-permission'], $declared->permission === null ? 'public' : $declared->permission->value);
        $this->assertSame($designed['x-rateLimitClass'], $declared->rateLimitClass->value);
        $this->assertSame($designed['x-freshProof'], $declared->freshProof->value);
        $this->assertSame($designed['x-scopes'], array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes));
        $statuses = array_values(array_filter(array_map(strval(...), array_keys($designed['responses'])), static fn (string $code): bool => $code[0] === '2'));
        $this->assertSame([(string) $status], $statuses);
        $this->assertSame($status, $declared->answerStatus ?? ($status === 204 ? 204 : 200));
        $this->assertFalse($declared->takesIdempotencyKey);
        $this->assertSame($designed['responses'][422]['x-refusalCodes'] ?? [], array_map(static fn (RefusalCode $code): string => $code->value, $declared->refusals));
    }

    /**
     * The operation's route.
     *
     * @param  string  $operationId  The operation.
     */
    private function routeOf(string $operationId): Route
    {
        $operations = $this->app->make(OperationDeclarations::class);
        foreach ($this->app['router']->getRoutes()->getRoutes() as $route) {
            if ($operations->isOperation($route) && $operations->operationId($route) === $operationId) {
                return $route;
            }
        }
        $this->fail("No route is the operation {$operationId}.");
    }

    /**
     * The operation as the designed contract has it.
     *
     * @param  string  $operationId  The operation.
     * @return array{0: string, 1: string, 2: array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, responses: array<int, array<string, mixed>>}}
     */
    private function designed(string $operationId): array
    {
        /** @var array{paths: array<string, array<string, mixed>>} $contract */
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($contract['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
                    /** @var array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, responses: array<int, array<string, mixed>>} $operation */
                    return [strtoupper($method), $path, $operation];
                }
            }
        }
        $this->fail("The designed contract has no operation {$operationId}.");
    }
}
