<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each operation of the providers tag, and each incoming-webhook operation of the hooks tag, declares on
 * its route exactly what the designed contract gives it (docs/design.md API-1, API-10): its method and
 * path, its permission, its rate limit class, its fresh proof, its scopes, whether it takes an
 * idempotency key, the refusals it answers by its rules and the status of its answer.
 */
final class ProvidersDeclarationsTest extends TestCase
{
    /**
     * The operations, by id.
     *
     * @return array<string, array{0: string}>
     */
    public static function operations(): array
    {
        $operations = [];
        foreach (['listProviders', 'readProvider', 'changeProviderSettings', 'changeProviderState', 'testProvider', 'listProviderFaults',
            'receiveIncomingWebhook', 'listIncomingWebhooks', 'readIncomingWebhook', 'replayIncomingWebhook'] as $operationId) {
            $operations[$operationId] = [$operationId];
        }

        return $operations;
    }

    #[DataProvider('operations')]
    public function test_the_route_declares_what_the_designed_contract_gives(string $operationId): void
    {
        [$method, $path, $designed] = $this->designed($operationId);
        $declared = $this->app->make(OperationDeclarations::class)->read($this->routeOf($operationId));
        $refusals = [];
        foreach ($designed['responses'] as $answer) {
            foreach ($answer['x-refusalCodes'] ?? [] as $code) {
                $refusals[] = $code;
            }
        }
        if ($operationId === 'receiveIncomingWebhook') {
            $refusals[] = RefusalCode::NoCredential->value;
        }

        $this->assertSame($method, $declared->method);
        $this->assertSame(ltrim($path, '/'), $declared->path);
        $this->assertSame($designed['x-permission'], $declared->permission === null ? 'public' : $declared->permission->value);
        $this->assertSame($designed['x-rateLimitClass'], $declared->rateLimitClass->value);
        $this->assertSame($designed['x-freshProof'], $declared->freshProof->value);
        $this->assertSame($designed['x-scopes'], array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes));
        $this->assertSame($operationId === 'testProvider', $declared->takesIdempotencyKey);
        $this->assertEqualsCanonicalizing($refusals, array_map(static fn (RefusalCode $code): string => $code->value, $declared->refusals));
        $success = array_values(array_filter(array_map(strval(...), array_keys($designed['responses'])), static fn (string $status): bool => $status[0] === '2'));
        // The door answers with no body, or with a body its provider gave for a proven call.
        $this->assertSame($operationId === 'receiveIncomingWebhook' ? ['200', '204'] : [(string) ($declared->answerStatus ?? 200)], $success);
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
     * @return array{0: string, 1: string, 2: array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, responses: array<int, array{x-refusalCodes?: list<string>}>}}
     */
    private function designed(string $operationId): array
    {
        /** @var array{paths: array<string, array<string, mixed>>} $contract */
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($contract['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
                    /** @var array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, responses: array<int, array{x-refusalCodes?: list<string>}>} $operation */
                    return [strtoupper($method), $path, $operation];
                }
            }
        }
        $this->fail("The designed contract has no operation {$operationId}.");
    }
}
