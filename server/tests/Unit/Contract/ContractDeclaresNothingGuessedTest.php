<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\TokenScope;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\SetResponseStatus;
use App\Services\Contract\CatalogueBlock;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\TypeSchemas;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\Bad\OneSentence;
use Tests\Unit\Contract\Samples\Bad\PagesWithoutCursor;
use Tests\Unit\Contract\Samples\Bad\ReturnsArray;
use Tests\Unit\Contract\Samples\Bad\ReturnsJsonResponse;
use Tests\Unit\Contract\Samples\Bad\ReturnsMutable;
use Tests\Unit\Contract\Samples\Bad\ReturnsUntypedList;
use Tests\Unit\Contract\Samples\Bad\TakesUuid;
use Tests\Unit\Contract\Samples\Bad\Undocumented;
use Tests\Unit\Contract\Samples\HalfDocumentedType;
use Tests\Unit\Contract\Samples\People\MakeUnsampled;
use Tests\Unit\Contract\Samples\People\ReadSketch;
use Tests\Unit\Contract\Samples\RulesHolder;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The generator infers nothing: what the code does not declare stops it, naming the operation and the thing (API-1,
 * API-2).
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
            ['returnsMutable (GET /api/v1/badMutables): Tests\Unit\Contract\Samples\Bad\MutableResource is not a final readonly resource class'],
            $this->problemsOf('get', '/badMutables', ReturnsMutable::class),
        );
        $this->assertSame(
            ['returnsJsonResponse (GET /api/v1/badResponses): the return type of '.ReturnsJsonResponse::class.'::__invoke is Illuminate\Http\JsonResponse, a response the operation makes itself, which declares nothing of its body; an answer is a resource class'],
            $this->problemsOf('get', '/badResponses', ReturnsJsonResponse::class),
        );
    }

    public function test_a_path_parameter_that_is_not_an_id_and_not_declared_stops_it(): void
    {
        $this->assertSame(
            ['returnsArray (GET /api/v1/badCodes/{badCode}): the path parameter badCode is not an id, and nothing declares what it holds'],
            array_slice($this->problemsOf('get', '/badCodes/{badCode}', ReturnsArray::class), 0, 1),
        );
    }

    public function test_a_path_parameter_named_like_a_shared_parameter_stops_it(): void
    {
        $this->app->make(PathParameterSchemas::class)->declare('limit', 'A sample\'s own limit.', pattern: '^[a-z]+$');

        $this->assertSame(
            ['readSketch (GET /api/v1/badLimits/{limit}/{sketchId}): the path parameter limit has the name of the shared parameter limit, which every list refers to'],
            $this->problemsOf('get', '/badLimits/{limit}/{sketchId}', ReadSketch::class),
        );
    }

    public function test_a_declaration_the_layer_does_not_know_stops_it(): void
    {
        $route = Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->get('/badDeclarations', ReturnsArray::class)
            ->middleware([CheckPermission::public(), RateLimit::using(RateLimitClass::PublicReading), CheckScope::none(), CheckReauthentication::class.':soon']);

        $this->assertSame(
            ['returnsArray (GET /api/v1/badDeclarations): The operation at api/v1/badDeclarations does not declare itself whole: names the reauthentication \'soon\', which is not in the catalogue'],
            $this->problems([$route]),
        );
    }

    public function test_a_body_under_204_a_page_without_its_fields_and_a_controller_without_a_header_or_a_description_stop_it(): void
    {
        $this->assertSame(
            ['readSketch (GET /api/v1/badStatuses/{sketchId}): it declares the answer status 204, which has no body, and answers a body'],
            $this->problemsOf('get', '/badStatuses/{sketchId}', ReadSketch::class, [SetResponseStatus::using(204)]),
        );
        RulesHolder::$rules = ['title' => ['sometimes', 'string']];
        $this->assertSame(
            ['pagesWithoutCursor (GET /api/v1/badPages): it answers a page of a list, and its request does not declare the page fields cursor, limit and returnTotalSize'],
            $this->problemsOf('get', '/badPages', PagesWithoutCursor::class),
        );
        $this->assertSame(
            ['undocumented (DELETE /api/v1/badHeaders): its controller '.Undocumented::class.' has no doc comment, whose first sentence is the operation\'s summary'],
            $this->problemsOf('delete', '/badHeaders', Undocumented::class),
        );
        $this->assertSame(
            ['oneSentence (DELETE /api/v1/badHeaders): its controller '.OneSentence::class.'\'s doc comment is one sentence; what follows it is the operation\'s description (API-9)'],
            $this->problemsOf('delete', '/badHeaders', OneSentence::class),
        );
    }

    public function test_a_body_and_a_record_with_no_example_and_a_property_with_no_words_stop_it(): void
    {
        $this->assertSame([
            'makeUnsampledRequest, taken by makeUnsampled, has no example',
            'unsampled, answered by makeUnsampled, has no example',
            "unsampled.note: the property says nothing of what it holds, in its own description or its type's",
        ], $this->problemsOf('post', '/unsampled', MakeUnsampled::class));
    }

    public function test_a_value_whose_case_says_nothing_of_what_it_means_stops_it(): void
    {
        try {
            $this->app->make(TypeSchemas::class)->enum(HalfDocumentedType::class, new SchemaRegistry);
            $this->fail('The enum was written.');
        } catch (ContractError $error) {
            $this->assertSame([HalfDocumentedType::class.'::Unsaid has no doc comment, which says what its value means'], $error->problems);
        }
    }

    public function test_a_catalogue_value_whose_case_says_nothing_of_what_it_means_stops_it(): void
    {
        $catalogues = $this->app->make(CatalogueBlock::class);
        $this->assertSame('Said.', $catalogues->meaning(HalfDocumentedType::class, HalfDocumentedType::Said));

        try {
            $catalogues->meaning(HalfDocumentedType::class, HalfDocumentedType::Unsaid);
            $this->fail('The empty meaning was written.');
        } catch (ContractError $error) {
            $this->assertSame([HalfDocumentedType::class.'::Unsaid has no doc comment, which says what its value means'], $error->problems);
        }
    }

    /**
     * What stops the generator for one operation declared whole.
     *
     * @param  string  $method  The method, lower case.
     * @param  string  $path  The path under `/api/v1`.
     * @param  class-string  $controller  The controller.
     * @param  list<string>  $more  Declarations beyond the four.
     * @return list<string>
     */
    private function problemsOf(string $method, string $path, string $controller, array $more = []): array
    {
        $route = Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->{$method}($path, $controller)->middleware([
            CheckPermission::allPermissions(),
            RateLimit::using(RateLimitClass::Admin),
            CheckReauthentication::using(Reauthentication::None),
            CheckScope::using(TokenScope::Everything),
            ...$more,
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
            $this->app->make(ContractGenerator::class)->generate($routes, SampleSketches::frame(), everyWebhook: false);
        } catch (ContractError $error) {
            return $error->problems;
        }
        $this->fail('The generator wrote a contract it should have refused.');
    }
}
