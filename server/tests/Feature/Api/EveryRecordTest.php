<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Models\Courses\Course;
use App\Models\Documents\Document;
use App\Models\Reports\SavedView;
use App\Services\Documents\DocumentBook;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\SavedViews;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Documents\DocumentWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\CourseFixture;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\AllOrNoRecordsPermissionAnswer;
use Tests\Support\Api\EveryRecordPermissionAnswer;
use Tests\Support\Api\Operations\ReadSampleStatus;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\FakeActorContext;

/**
 * A path that names no record gives a relationship nothing to reach (docs/design.md SEC-10, PRM-15): the
 * API layer asks the permission function whether the caller holds the permission for every record, and
 * refuses as not permitted otherwise; an operation on the caller's own records alone declares so and is
 * not asked, for a permission that `own`, `queueRole`, `audience` or `scopeSubject` gives, and its own code
 * asks the permission function of each record it answers: each list of them is called with a function
 * that refuses every record, and answers none. A permission a holding may be limited for is asked for
 * every record as well, unless the operation's own code asks each record. Every operation built is held
 * to the rule, with no list of them kept here, so an operation added edits nothing.
 */
final class EveryRecordTest extends ApiTestCase
{
    public function test_a_caller_who_holds_the_permission_only_through_a_relationship_is_refused_a_list_that_names_no_record(): void
    {
        $answers = $this->answers(forEveryRecord: false);

        $this->callOperation('GET', '/api/v1/roles', headers: ['Authorization' => 'Bearer member'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame([Permission::SystemRoleView], $answers->askedForEveryRecord);
    }

    public function test_a_caller_who_holds_the_permission_for_every_record_is_answered(): void
    {
        $this->answers(forEveryRecord: true);

        $this->callOperation('GET', '/api/v1/roles', headers: ['Authorization' => 'Bearer member'])->assertStatus(200);
    }

    public function test_every_built_operation_whose_path_names_no_record_is_asked_for_every_record_or_acts_on_own_records_alone(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $checked = 0;
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! $operations->isOperation($route) || $route->parameterNames() !== []) {
                continue;
            }
            $declared = $operations->read($route);
            $relationships = $declared->permission?->relationships() ?? [];
            if (($declared->permission?->mayBeLimitedTo() ?? []) !== []) {
                $checked++;
                $this->assertNotSame($declared->asksEachRecord, $declared->asksForEveryRecord(), "{$declared->operationId}: a limited holding passes the step for the operation, so it is asked for every record unless its own code asks each.");
            }
            if ($relationships === []) {
                $this->assertFalse($declared->ownRecordsOnly, "{$declared->operationId}: no relationship gives its permission, so it acts on no records of the caller's own.");
                if (($declared->permission?->mayBeLimitedTo() ?? []) === []) {
                    $this->assertFalse($declared->asksForEveryRecord(), "{$declared->operationId}: no relationship and no limited holding gives its permission, so the step for the operation has asked already.");
                }

                continue;
            }
            $checked++;
            if ($declared->ownRecordsOnly) {
                $this->assertNotSame([], array_intersect(array_map(static fn (Relationship $relationship): string => $relationship->value, CheckPermission::OWN_RECORD_RELATIONSHIPS), array_map(static fn (Relationship $relationship): string => $relationship->value, $relationships)), "{$declared->operationId}: a relationship that reaches the caller's own records gives its permission.");
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_every_built_list_of_own_records_alone_answers_no_record_the_permission_function_refuses(): void
    {
        $operations = $this->app->make(OperationDeclarations::class);
        $callers = $this->app->make(CallerFixture::class);
        $actors = $this->app->make(ActorContext::class);
        $this->assertInstanceOf(Document::class, $actors->actingAs(FakeActorContext::person(), fn (): Document|Refusal => $this->app->make(DocumentBook::class)->create(new DocumentWriting('A page for a set', "Read me.\n"), new PeopleSetChoice(PeopleSetKey::GoodStanding), true, null)));
        $this->assertInstanceOf(Course::class, $actors->actingAs(FakeActorContext::person(), fn (): Course => $this->app->make(CourseFixture::class)->forMembers()));
        $report = $this->app->make(ReportDefinitions::class)->find('peopleList');
        $this->assertNotNull($report);
        $read = 0;
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! $operations->isOperation($route) || $route->parameterNames() !== [] || $route->methods()[0] !== 'GET' || ! $operations->read($route)->ownRecordsOnly) {
                continue;
            }
            $declared = $operations->read($route);
            if (! in_array(TokenScope::Everything, $declared->scopes, true)) {
                // A list only a link's token calls, such as an address's subscriptions, is held to its one subject by its own part's tests.
                continue;
            }
            $signedIn = $actors->actingAs(FakeActorContext::person(), static fn (): array => $callers->signedIn());
            $headers = $signedIn['headers'];
            // Each list has a record of its caller's to answer: the pages for a set and the courses have one made above, and the caller has a saved view.
            $this->assertInstanceOf(SavedView::class, $actors->actingAs(FakeActorContext::person(), fn (): SavedView|Refusal => DB::transaction(fn (): SavedView|Refusal => $this->app->make(SavedViews::class)->create($signedIn['person'], $report, 'A view', null, []))));

            $route->flushController();
            $this->app->instance(PermissionAnswer::class, new AllOrNoRecordsPermissionAnswer(true));
            $allowed = $this->callOperation('GET', '/'.$declared->path, headers: $headers);
            if ($allowed->getStatusCode() === 400 && $allowed->json('error.fields.search') !== null) {
                // A search across the system needs its words, and each line it gives is read through the permission of its record's own list, as the search part's own tests hold.
                continue;
            }
            $allowed->assertStatus(200);
            if (! array_key_exists('items', (array) $allowed->json())) {
                // One answer with no path record and no list is the credential in use, which is the caller's by what it is.
                continue;
            }
            $read++;
            $this->assertTrue(self::holdsARecord($allowed), "{$declared->operationId}: with every record reached the list holds one, so the case below proves something.");

            // The route keeps the controller it made, with the permission function it was given.
            $route->flushController();
            $this->app->instance(PermissionAnswer::class, new AllOrNoRecordsPermissionAnswer(false));
            $refused = $this->callOperation('GET', '/'.$declared->path, headers: $headers);
            $this->assertFalse($refused->getStatusCode() === 200 && self::holdsARecord($refused), "{$declared->operationId}: it answered a record the permission function refused.");
            $this->assertContains($refused->getStatusCode(), [200, 404], $declared->operationId);
        }

        $this->assertGreaterThan(0, $read);
    }

    public function test_an_operation_for_own_records_with_an_audience_permission_passes_the_walk_and_is_not_asked_for_every_record(): void
    {
        $answers = $this->answers(forEveryRecord: false);
        $routes = [];
        Routes::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function () use (&$routes): void {
            $routes[] = Routes::get('/samplePages', ReadSampleStatus::class)->middleware([
                CheckPermission::ownRecords(Permission::MessagesDocumentRead),
                RateLimit::using(RateLimitClass::SignedInMember),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
            ]);
        });

        $this->assertSame([], array_values(array_filter($this->app->make(OperationDeclarations::class)->problems($routes[0]), static fn (string $problem): bool => ! str_contains($problem, 'names the controller'))));
        $this->callOperation('GET', '/api/v1/samplePages', headers: ['Authorization' => 'Bearer member'])->assertStatus(200);
        $this->assertSame([], $answers->askedForEveryRecord);
    }

    /**
     * Whether an answer holds a record: a list with an item, or a record of its own.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private static function holdsARecord(TestResponse $response): bool
    {
        $body = (array) $response->json();

        return array_key_exists('items', $body) ? $body['items'] !== [] : $body !== [];
    }

    /**
     * Bind a caller with a person's token and a permission function that lets them use any operation,
     * and answers the question for every record as told.
     *
     * @param  bool  $forEveryRecord  What it answers for every record.
     */
    private function answers(bool $forEveryRecord): EveryRecordPermissionAnswer
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $callers = new ScriptedCallerIdentifier;
        $callers->accept('member', new Caller(CredentialType::Token, $ids->next(), $ids->next(), [TokenScope::Everything]));
        $this->app->instance(CallerIdentifier::class, $callers);
        $answers = new EveryRecordPermissionAnswer($forEveryRecord);
        $this->app->instance(PermissionAnswer::class, $answers);

        return $answers;
    }
}
