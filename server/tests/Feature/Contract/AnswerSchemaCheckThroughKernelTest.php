<?php

declare(strict_types=1);

namespace Tests\Feature\Contract;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Services\Contract\AnswerSchemaCheck;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedPermissionAnswer;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The check `ApiTestCase` applies to every answer, on answers that came through the whole kernel: what
 * the API layer writes for an operation is what the operation's contract says, and a refusal the
 * operation does not declare is caught.
 */
final class AnswerSchemaCheckThroughKernelTest extends ApiTestCase
{
    private ScriptedPermissionAnswer $permissions;

    private PublicId $memberId;

    private SampleRecord $sample;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $callers = new ScriptedCallerIdentifier;
        $this->permissions = new ScriptedPermissionAnswer;
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->app->instance(CallerIdentifier::class, $callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        $book = SampleOperations::register($this->app);
        $ids = $this->app->make(PublicIdGenerator::class);
        $this->memberId = $ids->next();
        $this->sample = $book->add(new SampleRecord($ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $callers->accept('memberToken', new Caller(CredentialType::Token, $this->memberId, $ids->next(), [TokenScope::Everything]));
        foreach ([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersPersonEdit, Permission::MembersPersonSendEmailConfirmationLink] as $permission) {
            $this->permissions->hold($this->memberId, $permission);
        }
        $this->permissions->reach($this->memberId, $this->sample->id);
    }

    public function test_a_persons_record_as_the_layer_writes_it_is_its_schema(): void
    {
        $this->permissions->see($this->memberId, $this->sample->id, VisibilityClass::Name, VisibilityClass::Age, VisibilityClass::Admin);

        $this->assertSame([], $this->problemsOf($this->callOperation('GET', $this->path(), headers: $this->headers())->assertStatus(200)));
    }

    public function test_a_success_with_a_status_of_its_own_is_its_schema(): void
    {
        $this->permissions->see($this->memberId, $this->sample->id, VisibilityClass::Name);

        $this->assertSame([], $this->problemsOf($this->callOperation('POST', $this->path().'/changes', ['name' => 'New Name'], $this->headers())->assertStatus(201)));
    }

    public function test_a_persons_record_the_caller_sees_nothing_of_is_still_an_object(): void
    {
        // The answer writer writes a record with no field left as a JSON list, [], where its schema is an
        // object: the check finds it, and the writer is to cast the fields it writes to an object.
        $this->assertSame([], $this->problemsOf($this->callOperation('POST', $this->path().'/changes', ['name' => 'New Name'], $this->headers())->assertStatus(201)));
    }

    public function test_a_declared_refusal_is_named_under_its_status(): void
    {
        $this->assertSame([], $this->problemsOf($this->callOperation('POST', $this->path().'/changes', ['name' => 'refuse'], $this->headers())->assertStatus(422)));
    }

    public function test_a_record_not_found_is_named(): void
    {
        $missing = '/api/v1/samples/'.$this->app->make(PublicIdGenerator::class)->next()->value;

        $this->assertSame([], $this->problemsOf($this->callOperation('GET', $missing, headers: $this->headers())->assertStatus(404)));
    }

    public function test_an_answer_with_no_body_is_its_schema(): void
    {
        $this->assertSame([], $this->problemsOf($this->callOperation('DELETE', $this->path(), headers: $this->headers())->assertStatus(204)));
    }

    public function test_a_public_answer_is_its_schema(): void
    {
        $this->assertSame([], $this->problemsOf($this->callOperation('GET', '/api/v1/sampleStatus')->assertStatus(200)));
    }

    public function test_a_refusal_the_operation_does_not_declare_is_caught(): void
    {
        $response = $this->call('POST', $this->path().'/changes', [], [], [],
            [...$this->transformHeadersToServerVars($this->headers()), 'CONTENT_TYPE' => 'application/json'], '{"name":"undeclared"}');

        $this->assertSame(['changeSample (POST /api/v1/samples/{sampleId}/changes) refused with sameRecord under 422, which its contract does not name there'], $this->problemsOf($response));
    }

    /**
     * The sample's path.
     */
    private function path(): string
    {
        return '/api/v1/samples/'.$this->sample->id->value;
    }

    /**
     * The member's credential.
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer memberToken'];
    }

    /**
     * What the check finds in one answer, as `ApiTestCase` asks it.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return list<string>
     */
    private function problemsOf(TestResponse $response): array
    {
        $route = $response->baseRequest instanceof Request ? $response->baseRequest->route() : null;
        $this->assertInstanceOf(Route::class, $route);

        return $this->app->make(AnswerSchemaCheck::class)->problems($route, $response->getStatusCode(), (string) $response->getContent());
    }
}
