<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each operation of the settings, system and audit tags declares on its route exactly what the designed
 * contract gives it (docs/design.md API-1, API-10): its method and path, its permission, its rate limit
 * class, its fresh proof, its scopes and the refusals of its own.
 */
final class SystemDeclarationsTest extends TestCase
{
    /**
     * The operations, by id.
     *
     * @return array<string, array{0: string}>
     */
    public static function operations(): array
    {
        $ids = ['listSettings', 'readSetting', 'setSetting', 'patchSetting', 'readHealth', 'readSpecification', 'readOrganization', 'listAuditEntries', 'listLogEntries'];

        return array_combine($ids, array_map(static fn (string $id): array => [$id], $ids));
    }

    #[DataProvider('operations')]
    public function test_the_route_declares_what_the_designed_contract_gives(string $operationId): void
    {
        [$method, $path, $designed] = $this->designed($operationId);
        $declared = $this->app->make(OperationDeclarations::class)->read($this->routeOf($operationId));

        $this->assertSame($method, $declared->method);
        $this->assertSame(ltrim($path, '/'), $declared->path);
        $this->assertSame($designed['x-permission'], $declared->permission === null ? 'public' : $declared->permission->value);
        $this->assertSame($designed['x-rateLimitClass'], $declared->rateLimitClass->value);
        $this->assertSame($designed['x-freshProof'], $declared->freshProof->value);
        $this->assertSame($designed['x-scopes'], array_map(static fn (TokenScope $scope): string => $scope->value, $declared->scopes));
        $this->assertNull($declared->answerStatus);
        $this->assertFalse($declared->takesIdempotencyKey);
        $own = [];
        foreach ($designed['responses'] as $response) {
            if (is_array($response) && is_array($response['x-refusalCodes'] ?? null)) {
                $own = [...$own, ...$response['x-refusalCodes']];
            }
        }
        $this->assertSame($own, array_map(static fn (RefusalCode $code): string => $code->value, $declared->refusals));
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
     * @return array{0: string, 1: string, 2: array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, responses: array<string, mixed>}}
     */
    private function designed(string $operationId): array
    {
        /** @var array{paths: array<string, array<string, mixed>>} $contract */
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($contract['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
                    /** @var array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, responses: array<string, mixed>} $operation */
                    return [strtoupper($method), $path, $operation];
                }
            }
        }
        $this->fail("The designed contract has no operation {$operationId}.");
    }
}
