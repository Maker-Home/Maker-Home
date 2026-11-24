<?php

declare(strict_types=1);

namespace Tests\Feature\Scheduling;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Requests\System\ListJobQueueItemsRequest;
use App\Http\Requests\Jobs\ListScheduledJobRunsRequest;
use App\Http\Requests\Jobs\ScheduleJobRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Scheduling\SchedulableJobs;
use Database\Fixtures\PersonFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\FakeActorContext;
use Tests\Support\Scheduling\RecordingSchedulableJob;

/**
 * The base of the jobs tag's operation tests: callers named by bearer token, the tag's own permission
 * fake, reauthentications the test gives, and the test's own schedulable job registered beside the real ones.
 *
 * A row a test schedules is on a schedule no other test's tick fires (`morning`, or once at a time to
 * come), since the run's database is shared by every test and rows are residue by design.
 */
abstract class JobsTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected JobsPermissions $permissions;

    protected ScriptedReauthentications $reauthentications;

    protected PublicIdGenerator $ids;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new JobsPermissions;
        $this->reauthentications = new ScriptedReauthentications;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(ReauthenticationVerifier::class, $this->reauthentications);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->app->make(SchedulableJobs::class)->register(RecordingSchedulableJob::class);
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound, which
     * the API layer's input step would otherwise hand the next call within this application.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, ScheduleJobRequest::class, ListScheduledJobRunsRequest::class, ListJobQueueItemsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person on file signed in with a token of the given scope; the token is the person's id.
     *
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), fn (): Person => $this->app->make(PersonFixture::class)->person())->publicId();
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * A name no other test uses, for a thing or a queue.
     *
     * @param  string  $prefix  What it is for.
     */
    protected function ownName(string $prefix): string
    {
        return $prefix.'-'.$this->ids->next()->value;
    }
}
