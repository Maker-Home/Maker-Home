<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\ReauthenticationRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A standing reauthentication through the API layer (docs/design.md SEC-59, R423, R424): one reauthentication given in a
 * browser's sign-in session covers, for an hour, each action the design's tables put under a standing
 * reauthentication, whatever part it belongs to, and none after. That it never covers an action that changes how
 * the person signs in is held by EachTimeReauthenticationTest beside the security operations.
 */
final class StandingReauthenticationTest extends SignInTestCase
{
    /**
     * Three actions from different parts that a standing reauthentication covers: about roles, settings and a person.
     *
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function standingActions(): array
    {
        return [
            'giving a role' => ['POST', '/api/v1/people/{person}/givenRoles', ['roleId' => '{role}']],
            'changing a system setting' => ['PUT', '/api/v1/settings/reauthenticationSeconds', ['value' => 3600]],
            'suspending a person' => ['POST', '/api/v1/people/{person}/suspend', ['reason' => 'A sample reason.']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('standingActions')]
    public function test_one_reauthentication_covers_the_action_inside_the_hour_and_not_after(string $method, string $path, array $body): void
    {
        $admin = $this->systemAdmin();
        $this->mayAlsoSuspend($admin['person']);
        $other = $this->people->withSignIn();
        $path = str_replace('{person}', $other->public_id, $path);
        // A role on record, since the id a body names is looked for before a reauthentication is asked.
        $body = array_map(fn (mixed $value): mixed => $value === '{role}' ? $this->app->make(RoleService::class)->create(new RoleDefinition('Sample role', [Permission::EventsEventView]))->public_id : $value, $body);
        $this->callOperation($method, $path, $body, $admin['headers'])->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->giveStandingReauthentication($admin);

        $this->travel(50)->minutes();

        $inside = $this->callOperation($method, $path, $body, $this->freshTokenOf($admin));
        $this->assertNotSame('reauthenticationNeeded', $inside->json('error.code'), 'Fifty minutes on, the reauthentication given for another action covers this one.');

        $this->travel(20)->minutes();

        $this->callOperation($method, $path, $body, $this->freshTokenOf($admin))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    /**
     * Ask for a reauthentication for an action a standing reauthentication covers, and give it with the second factor, as the
     * dialog would.
     *
     * @param  array{session: SignInSession, client: Client, headers: array<string, string>}  $caller  The caller.
     */
    private function giveStandingReauthentication(array $caller): void
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'listLogEntries',
            'pathParameters' => new \stdClass,
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);
        $reauthentications = $this->app->make(ReauthenticationRepository::class);
        $reauthentication = (new ReauthenticationRecord)->newQuery()->where('public_id', $asked->json('id'))->firstOrFail();
        $this->assertInstanceOf(ReauthenticationRecord::class, $reauthentications->grant($reauthentication, $caller['session'], SignInFactor::AuthenticatorCode));
    }

    /**
     * A new token on the same sign-in session, as the client has after renewing the one that ended.
     *
     * @param  array{session: SignInSession, client: Client, secret: string}  $signedIn  The signed-in caller.
     * @return array<string, string> The headers that carry it.
     */
    private function freshTokenOf(array $signedIn): array
    {
        $client = ['client' => $signedIn['client'], 'secret' => $signedIn['secret'], 'returnAddress' => $signedIn['client']->redirect_uris[0]];
        $tokens = $this->callers->exchange($client, $this->callers->authorize($signedIn['session'], $client));

        return ['Authorization' => 'Bearer '.$tokens['access_token']];
    }

    /**
     * Give the system admin a role that may also suspend a person, which being a system admin alone does
     * not give.
     *
     * @param  Person  $person  The system admin.
     */
    private function mayAlsoSuspend(Person $person): void
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Suspends people', [Permission::MembersPersonView, Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));
    }
}
