<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Http\Requests\Audit\ListAuditTransactionsRequest;
use App\Http\Requests\Audit\ListLogEntriesRequest;
use App\Http\Requests\PagedListRequest;
use App\Http\Requests\Settings\ChangeSettingRequest;
use App\Http\Requests\Settings\SetSettingRequest;
use App\Support\Api\Caller;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The base of the settings, system and audit operations' tests.
 *
 * It gives each test callers named by bearer token, the parts' own permission fake, reauthentications the test gives,
 * and settings declared under names of each test's own, since the run's settings table keeps what every earlier test
 * stored.
 */
abstract class SystemTestCase extends ApiTestCase
{
    protected ScriptedCallerIdentifier $callers;

    protected SystemPermissions $permissions;

    protected ScriptedReauthentications $reauthentications;

    protected PublicIdGenerator $ids;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new SystemPermissions;
        $this->reauthentications = new ScriptedReauthentications;
        $this->reauthentications->given = true;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->swap(Authorizer::class, $this->permissions);
        $this->swap(ReauthenticationVerifier::class, $this->reauthentications);
        $this->ids = $this->app->make(PublicIdGenerator::class);
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound, which
     * the API layer's input step would otherwise hand to the next call within this one application.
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
        foreach ([PagedListRequest::class, SetSettingRequest::class, ChangeSettingRequest::class, ListAuditEntriesRequest::class, ListAuditTransactionsRequest::class, ListLogEntriesRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * A person signed in with a token of the given scope, holding the permissions given; the token is
     * the person's id.
     *
     * @param  list<Permission>  $permissions  What the person holds.
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(array $permissions = [], TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->ids->next();
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        foreach ($permissions as $permission) {
            $this->permissions->grant($personId, $permission);
        }

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * Declare a setting under a name no other test uses.
     *
     * @param  SettingType  $type  Its type.
     * @param  string|int|bool|array<array-key, mixed>  $default  Its default.
     * @param  bool  $secret  Whether it is a secret.
     */
    protected function declareSetting(SettingType $type, string|int|bool|array $default, bool $secret = false): SettingDeclaration
    {
        $declaration = new SettingDeclaration('sample'.$this->ids->next()->value, $type, $default, $secret);
        $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::SysSettings);

        return $declaration;
    }
}
