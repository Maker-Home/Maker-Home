<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Http\Middleware\RespondToOrigins;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Tests\ApiTestCase;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\ScriptedAuthorizer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The origin rule (docs/design.md SEC-49, EVT-16, API-16), on sample operations that exist only in the
 * tests: any origin may read a public operation's answer, its refusals included, and no origin may read
 * the answer of an operation that takes a credential.
 */
final class OriginRuleTest extends ApiTestCase
{
    private const string OTHER_SITE = 'https://another-site.example.org';

    private ScriptedCallerIdentifier $callers;

    private ScriptedAuthorizer $permissions;

    private PublicId $memberId;

    private SampleRecord $sample;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new ScriptedAuthorizer;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->swap(ReauthenticationVerifier::class, new ScriptedReauthentications);
        $book = SampleOperations::register($this->app);
        $ids = $this->app->make(PublicIdGenerator::class);
        $this->memberId = $ids->next();
        $this->sample = $book->add(new SampleRecord($ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $this->callers->accept('memberToken', new Caller(CredentialType::Token, $this->memberId, $ids->next(), [TokenScope::Everything]));
    }

    public function test_any_origin_may_read_a_public_operations_answer_and_its_refusal(): void
    {
        $answered = $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['Origin' => self::OTHER_SITE]);
        $refused = $this->callOperation('GET', '/api/v1/sampleStatus?extra=1', headers: ['Origin' => self::OTHER_SITE]);
        $health = $this->callOperation('GET', '/api/v1/health', headers: ['Origin' => self::OTHER_SITE]);

        $answered->assertStatus(200);
        $refused->assertStatus(400);
        $this->assertSame(['*', '*', '*'], [$answered->headers->get(RespondToOrigins::HEADER), $refused->headers->get(RespondToOrigins::HEADER), $health->headers->get(RespondToOrigins::HEADER)]);
        $this->assertNull($answered->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_no_origin_may_read_the_answer_of_an_operation_that_takes_a_credential(): void
    {
        $this->permissions->grant($this->memberId, Permission::MembersPersonView);
        $this->permissions->authorize($this->memberId, $this->sample->id);

        $answered = $this->callOperation('GET', '/api/v1/samples/'.$this->sample->id->value, headers: ['Origin' => self::OTHER_SITE, 'Authorization' => 'Bearer memberToken']);
        $refused = $this->callOperation('GET', '/api/v1/samples/'.$this->sample->id->value, headers: ['Origin' => self::OTHER_SITE]);
        $unknown = $this->callOperation('GET', '/api/v1/noSuchThing', headers: ['Origin' => self::OTHER_SITE]);

        $answered->assertStatus(200);
        $refused->assertStatus(401);
        $unknown->assertStatus(404);
        $this->assertSame([null, null, null], [$answered->headers->get(RespondToOrigins::HEADER), $refused->headers->get(RespondToOrigins::HEADER), $unknown->headers->get(RespondToOrigins::HEADER)]);
    }
}
