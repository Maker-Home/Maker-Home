<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Services\Contract\ContractGenerator;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\Bad\ReturnsArray;
use Tests\Unit\Contract\Samples\Bad\ReturnsMutable;
use Tests\Unit\Contract\Samples\Bad\ReturnsUntypedList;
use Tests\Unit\Contract\Samples\Bad\TakesUuid;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The generator infers nothing: what the code does not declare stops it, with an error that names the
 * operation and the thing (docs/design.md API-1, D171).
 */
final class ContractDeclaresNothingGuessedTest extends TestCase
{
    public function test_a_rule_with_no_translation_and_a_field_with_no_type_stop_it(): void
    {
        $problems = $this->problemsOf('post', '/badInputs', TakesUuid::class);

        $this->assertSame([
            'takesUuid (POST /api/v1/badInputs): Tests\Unit\Contract\Samples\Bad\UuidRequest field reference: the rule uuid has no translation into the contract',
            'takesUuid (POST /api/v1/badInputs): Tests\Unit\Contract\Samples\Bad\UuidRequest field anything: no rule names its type',
        ], $problems);
    }

    public function test_a_list_with_no_declared_items_stops_it(): void
    {
        $this->assertSame(
            ['returnsUntypedList (GET /api/v1/badLists): Tests\Unit\Contract\Samples\Bad\UntypedList::$things: array<mixed> is not a type an answer can carry; a list is list<Type>, a map array<string, Type>'],
            $this->problemsOf('get', '/badLists', ReturnsUntypedList::class),
        );
    }

    public function test_an_answer_that_is_not_a_resource_class_stops_it(): void
    {
        $this->assertSame(
            ['returnsArray (GET /api/v1/badArrays): the return type of Tests\Unit\Contract\Samples\Bad\ReturnsArray::__invoke is array, which an operation cannot answer'],
            $this->problemsOf('get', '/badArrays', ReturnsArray::class),
        );
        $this->assertSame(
            ['returnsMutable (GET /api/v1/badMutables): Tests\Unit\Contract\Samples\Bad\MutableAnswer is not a final readonly resource class'],
            $this->problemsOf('get', '/badMutables', ReturnsMutable::class),
        );
    }

    public function test_a_path_parameter_that_is_not_an_id_and_not_declared_stops_it(): void
    {
        $this->assertSame(
            ['returnsArray (GET /api/v1/badCodes/{badCode}): the path parameter badCode is not an id, and nothing declares what it holds'],
            array_slice($this->problemsOf('get', '/badCodes/{badCode}', ReturnsArray::class), 0, 1),
        );
    }

    public function test_a_declaration_the_layer_does_not_know_stops_it(): void
    {
        $route = Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->get('/badDeclarations', ReturnsArray::class)
            ->middleware([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckScope::none(), CheckFreshProof::class.':soon']);

        $this->assertSame(
            ['returnsArray (GET /api/v1/badDeclarations): The operation at api/v1/badDeclarations does not declare itself whole: names the fresh proof \'soon\', which is not in the catalogue'],
            $this->problems([$route]),
        );
    }

    /**
     * What stops the generator for one operation declared whole.
     *
     * @param  string  $method  The method, lower case.
     * @param  string  $path  The path under `/api/v1`.
     * @param  class-string  $controller  The controller.
     * @return list<string>
     */
    private function problemsOf(string $method, string $path, string $controller): array
    {
        $route = Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->{$method}($path, $controller)->middleware([
            CheckPermission::using(Permission::MembersPersonView),
            RateLimit::using(RateLimitClass::Admin),
            CheckFreshProof::using(FreshProof::None),
            CheckScope::using(TokenScope::Everything),
        ]);

        return $this->problems([$route]);
    }

    /**
     * What stops the generator for some routes.
     *
     * @param  list<\Illuminate\Routing\Route>  $routes  The routes.
     * @return list<string>
     */
    private function problems(array $routes): array
    {
        try {
            $this->app->make(ContractGenerator::class)->generate($routes, SampleSketches::frame());
        } catch (ContractError $error) {
            return $error->problems;
        }
        $this->fail('The generator wrote a contract it should have refused.');
    }
}
