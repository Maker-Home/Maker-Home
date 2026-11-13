<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\CallerIdentifier;
use App\Contracts\FreshProofVerifier;
use App\Contracts\HookAnnouncer;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
use App\Http\Requests\Memberships\AssignMembershipRequest;
use App\Http\Requests\Memberships\ChangePlanRequest;
use App\Http\Requests\Memberships\CreatePlanRequest;
use App\Http\Requests\Memberships\ListMembershipsRequest;
use App\Http\Requests\PagedListRequest;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Audit\Actor;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclarations;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\RecordingHookAnnouncer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Api\ScriptedFreshProofs;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * The base of the memberships part's integration and operation tests: a person acting, hooks recorded,
 * every setting at its default as values a test can change, callers named by bearer token, the part's
 * own permission fake, fresh proofs the test gives, and the people and memberships fixtures.
 */
abstract class MembershipsTestCase extends ApiTestCase
{
    protected FakeActorContext $actors;

    protected RecordingHookAnnouncer $hooks;

    protected StaticSettings $settings;

    protected ScriptedCallerIdentifier $callers;

    protected MembershipsPermissions $permissions;

    protected ScriptedFreshProofs $proofs;

    protected PublicIdGenerator $ids;

    protected PersonFixture $people;

    protected MembershipFixture $fixture;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->actors = new FakeActorContext(FakeActorContext::person());
        $this->app->instance(ActorContext::class, $this->actors);
        $this->hooks = new RecordingHookAnnouncer($this->app->make(ConnectionInterface::class));
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->app->instance(SettingsReader::class, $this->settings);
        $this->callers = new ScriptedCallerIdentifier;
        $this->permissions = new MembershipsPermissions;
        $this->proofs = new ScriptedFreshProofs;
        $this->proofs->given = true;
        $this->app->instance(CallerIdentifier::class, $this->callers);
        $this->app->instance(PermissionAnswer::class, $this->permissions);
        $this->app->instance(FreshProofVerifier::class, $this->proofs);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        $this->people = $this->app->make(PersonFixture::class);
        $this->fixture = $this->app->make(MembershipFixture::class);
    }

    /**
     * Call an operation, as the base class does, then forget the form request the call bound, which the
     * API layer's input step would otherwise hand to the next call within this one application, and put
     * back the person acting for the fixtures.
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
        foreach ([PagedListRequest::class, CreatePlanRequest::class, ChangePlanRequest::class, AssignMembershipRequest::class, ListMembershipsRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }
        $this->actors->actAs(FakeActorContext::person());

        return $response;
    }

    /**
     * A person on file, signed in with a token of the given scope and holding the permissions given;
     * the token is the person's id.
     *
     * @param  list<Permission>  $permissions  What they hold.
     * @param  TokenScope  $scope  The token's scope.
     * @param  ?Person  $person  Who; a new adult when null.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    protected function signedIn(array $permissions = [], TokenScope $scope = TokenScope::Everything, ?Person $person = null): array
    {
        $person ??= $this->people->person();
        $personId = $person->publicId();
        $credential = $scope === TokenScope::PersonalToken ? CredentialKind::PersonalToken : CredentialKind::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));
        $this->permissions->hold($personId, ...$permissions);

        return [$person, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * The actor of an import run.
     */
    protected static function importActor(): Actor
    {
        return new Actor(origin: ActorOrigin::Import, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: 'import');
    }

    /**
     * The hooks of one name announced so far about one membership.
     *
     * @param  HookName  $name  The hook.
     * @param  string  $membershipId  The membership's public id.
     * @return list<array<string, string|int|bool|null>>
     */
    protected function announced(HookName $name, string $membershipId): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$hook, $facts]) {
            if ($hook === $name && ($facts['membershipId'] ?? null) === $membershipId) {
                $about[] = $facts;
            }
        }

        return $about;
    }

    /**
     * How many audit entries the trail holds, so a test can show that reading stored nothing.
     */
    protected function auditEntries(): int
    {
        return DB::table('audit_entries')->count();
    }

    /**
     * A query over one of the records, for reading back what a service stored.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model  The record's model.
     * @return Builder<TModel>
     */
    protected function stored(string $model): Builder
    {
        return (new $model)->newQuery();
    }

    /**
     * A public id that names nothing.
     */
    protected function unknownId(): PublicId
    {
        return $this->ids->next();
    }
}
