<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Support\Api\Caller;
use App\Support\PublicIdGenerator;
use Carbon\CarbonImmutable;
use Tests\ApiTestCase;
use Tests\Support\Api\SampleOperations;
use Tests\Support\Api\SampleRecord;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedPermissionAnswer;

/**
 * A token of any scope may call a public operation (docs/design.md API-24; decision 39 of the plan): the
 * scope step consults no scope there, since a token can always do what the public can. The same token is
 * refused an operation whose scopes do not include its own.
 */
final class PublicOperationScopesTest extends ApiTestCase
{
    public function test_a_link_scoped_token_reaches_a_public_operation_and_no_other(): void
    {
        $ids = $this->app->make(PublicIdGenerator::class);
        $book = SampleOperations::register($this->app);
        $sample = $book->add(new SampleRecord($ids->next(), 'Sample Person', CarbonImmutable::now()->subYears(30)->toDateString()));
        $personId = $ids->next();
        $callers = new ScriptedCallerIdentifier;
        foreach (TokenScope::cases() as $scope) {
            $credential = $scope === TokenScope::PersonalToken ? CredentialKind::PersonalToken : CredentialKind::Token;
            $callers->accept($scope->value, new Caller($credential, $personId, $ids->next(), [$scope]));
        }
        $this->app->instance(CallerIdentifier::class, $callers);
        $permissions = new ScriptedPermissionAnswer;
        $permissions->hold($personId, Permission::MembersPersonView);
        $permissions->reach($personId, $sample->id);
        $this->app->instance(PermissionAnswer::class, $permissions);

        foreach (TokenScope::cases() as $scope) {
            $this->callOperation('GET', '/api/v1/sampleStatus', headers: ['Authorization' => 'Bearer '.$scope->value])->assertStatus(200);
            $this->callOperation('GET', '/api/v1/health', headers: ['Authorization' => 'Bearer '.$scope->value])->assertStatus(200);
        }
        $this->callOperation('GET', '/api/v1/samples/'.$sample->id->value, headers: ['Authorization' => 'Bearer '.TokenScope::PayLink->value])
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/samples/'.$sample->id->value, headers: ['Authorization' => 'Bearer '.TokenScope::HandOver->value])
            ->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
    }
}
