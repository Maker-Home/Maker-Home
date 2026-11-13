<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\OperationDeclarations;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each operation of the people tag, and the one sign-in operation the people part answers, declares on
 * its route exactly what the designed contract gives it (docs/design.md API-1, API-4, API-10): its method
 * and path, its permission, its rate limit class, its fresh proof, its scopes, whether it takes an
 * idempotency key, the refusals it answers by its own rules and the status of its answer.
 */
final class PeopleDeclarationsTest extends TestCase
{
    /** The refusals of the layer's own that a designed 403 lists for every operation with a permission. */
    private const array LAYER_FORBIDDEN = ['permissionMissing', 'scopeExcludes', 'secondFactorNeeded', 'freshProofNeeded'];

    /**
     * The operations, by id.
     *
     * @return array<string, array{0: string}>
     */
    public static function operations(): array
    {
        $ids = [
            'listPeople', 'createPerson', 'readPerson', 'updatePersonDetails', 'changePersonName', 'changePersonDateOfBirth',
            'listPossibleDuplicates', 'mergePeople', 'mergePeopleWithSignIn', 'suspendPerson', 'reinstatePerson',
            'addGuardian', 'removeGuardian', 'readHousehold', 'changeSignInAddressForPerson',
        ];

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
        $successes = array_values(array_filter(array_map(strval(...), array_keys($designed['responses'])), static fn (string $status): bool => $status[0] === '2'));
        $this->assertSame($successes, [(string) ($declared->answerStatus ?? ($successes === ['204'] ? 204 : 200))]);
        $takesKey = in_array('Idempotency-Key', array_column(array_filter($designed['parameters'] ?? [], 'is_array'), 'name'), true)
            || in_array('#/components/parameters/idempotencyKey', array_column($designed['parameters'] ?? [], '$ref'), true);
        $this->assertSame($takesKey, $declared->takesIdempotencyKey);
        $own = [];
        foreach ($designed['responses'] as $answer) {
            $own = [...$own, ...array_diff($answer['x-refusalCodes'] ?? [], self::LAYER_FORBIDDEN)];
        }
        $declaredCodes = array_map(static fn (RefusalCode $code): string => $code->value, $declared->refusals);
        sort($own);
        sort($declaredCodes);
        $this->assertSame($own, $declaredCodes);
    }

    public function test_the_household_conflict_is_in_the_designed_catalogue_with_the_status_of_its_kind(): void
    {
        /** @var array{x-catalogues: array{refusalCodes: array<string, array{status: int}>}} $contract */
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(409, $contract['x-catalogues']['refusalCodes']['householdConflict']['status']);
        $this->assertSame(RefusalCode::HouseholdConflict, RefusalCode::from('householdConflict'));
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
     * @return array{0: string, 1: string, 2: array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, parameters?: list<array<string, string>>, responses: array<int, array{x-refusalCodes?: list<string>}>}}
     */
    private function designed(string $operationId): array
    {
        /** @var array{paths: array<string, array<string, mixed>>} $contract */
        $contract = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/api/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($contract['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if (is_array($operation) && ($operation['operationId'] ?? null) === $operationId) {
                    /** @var array{x-permission: string, x-rateLimitClass: string, x-freshProof: string, x-scopes: list<string>, parameters?: list<array<string, string>>, responses: array<int, array{x-refusalCodes?: list<string>}>} $operation */
                    return [strtoupper($method), $path, $operation];
                }
            }
        }
        $this->fail("The designed contract has no operation {$operationId}.");
    }
}
