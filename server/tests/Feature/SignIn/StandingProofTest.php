<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\SignIn\FreshProofs;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Models\SignIn\Client;
use App\Models\SignIn\FreshProof as FreshProofRecord;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A standing proof through the API layer (docs/design.md SEC-59, R423, R424): one proof given in a
 * browser's sign-in session covers, for an hour, each action the design's tables put under a standing
 * proof, whatever part it belongs to, and none after. That it never covers an action that changes how
 * the person signs in is held by EachTimeProofTest beside the security operations.
 */
final class StandingProofTest extends SignInTestCase
{
    /**
     * Three actions from different parts that a standing proof covers: about roles, settings and a person.
     *
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function standingActions(): array
    {
        return [
            'giving a role' => ['POST', '/api/v1/people/{person}/givenRoles', ['roleId' => 'NoSuchRole000000000000']],
            'changing a system setting' => ['PUT', '/api/v1/settings/freshProofSeconds', ['value' => 3600]],
            'suspending a person' => ['PUT', '/api/v1/people/{person}/suspension', ['reason' => 'A sample reason.']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('standingActions')]
    public function test_one_proof_covers_the_action_inside_the_hour_and_not_after(string $method, string $path, array $body): void
    {
        $admin = $this->systemAdmin();
        $this->mayAlsoSuspend($admin['person']);
        $other = $this->people->withSignIn();
        $path = str_replace('{person}', $other->public_id, $path);
        $this->callOperation($method, $path, $body, $admin['headers'])->assertJsonPath('error.code', 'freshProofNeeded');
        $this->giveStandingProof($admin);

        $this->travel(50)->minutes();

        $inside = $this->callOperation($method, $path, $body, $this->freshTokenOf($admin));
        $this->assertNotSame('freshProofNeeded', $inside->json('error.code'), 'Fifty minutes on, the proof given for another action covers this one.');

        $this->travel(20)->minutes();

        $this->callOperation($method, $path, $body, $this->freshTokenOf($admin))->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');
    }

    /**
     * Ask for a proof for an action a standing proof covers, and give it with the second factor, as the
     * dialog would.
     *
     * @param  array{session: SignInSession, client: Client, headers: array<string, string>}  $caller  The caller.
     */
    private function giveStandingProof(array $caller): void
    {
        $asked = $this->callOperation('POST', '/api/v1/freshProofRequests', [
            'operationId' => 'listLogEntries',
            'pathParameters' => new \stdClass,
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);
        $proofs = $this->app->make(FreshProofs::class);
        $proof = (new FreshProofRecord)->newQuery()->where('public_id', $asked->json('id'))->firstOrFail();
        $this->assertInstanceOf(FreshProofRecord::class, $proofs->give($proof, $caller['session'], SignInFactor::AuthenticatorCode));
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
        $levels = [];
        foreach (AreaLevels::everywhere(Level::None)->all() as $area => $none) {
            $levels[$area] = $area === 'members' ? Level::Manage : $none;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Suspends people', new AreaLevels($levels), [Permission::MembersPersonSuspend]));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, null));
    }
}
