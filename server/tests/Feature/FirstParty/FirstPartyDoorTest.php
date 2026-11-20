<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Http\Middleware\FirstPartyOnly;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Support\ActedBy;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\FirstParty\FirstPartySampleOperations;
use Tests\Support\FirstParty\WithholdingPermissionAnswer;

/**
 * The first-party step (docs/design.md API-13, API-17, SEC-54), each row of what it refuses: a call with
 * no key, with a key that does not hold the mark, or whose client is removed, is answered
 * `permissionMissing` naming the mark before a browser's session is opened or anything is counted; a
 * call that states no address of the person, or an address of the frontend that is not its key's own
 * client's, is `malformed` naming the header; a token sent with an operation that takes the key alone
 * is `malformed`; and a call that passes is the system's doing, vouched for by the key.
 */
final class FirstPartyDoorTest extends FirstPartyTestCase
{
    public function test_a_marked_key_stating_both_addresses_passes_as_the_systems_doing_vouched_for_by_the_key(): void
    {
        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers(more: [FirstPartyCall::DEVICE_HEADER => '  '.str_repeat('b', 250)]));

        $response->assertStatus(200);
        $this->assertSame([
            'actorType' => 'system',
            'actorCredential' => 'none',
            'actorCause' => 'frontendSignIn',
            'actorKeyId' => null,
            'vouchingKeyId' => $this->frontend->key->public_id,
            'statedAddress' => '203.0.113.40',
            'openTransactions' => 1,
            'pressedAs' => null,
            'device' => str_repeat('b', 200),
            'origin' => $this->frontend->origin,
            'cookieSeen' => false,
        ], ApiTestCase::withoutTags($response->json()));
        $this->assertTrue($this->hasRow($this->handleOf($response)));
    }

    public function test_no_key_is_answered_permission_missing_naming_the_mark_and_opens_no_session(): void
    {
        $sessions = DB::table('sessions')->count();
        $headers = $this->frontend->headers();
        unset($headers[KeyOnlyCallerIdentifier::KEY_HEADER]);

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $headers);

        $this->assertMarkMissing($response);
        $this->assertNull($response->headers->get(FirstPartyCall::HANDLE_HEADER));
        $this->assertSame($sessions, DB::table('sessions')->count());
    }

    public function test_a_frontends_key_without_the_mark_is_answered_permission_missing_and_opens_no_session(): void
    {
        $unmarked = $this->app->make(IntegrationKeyService::class)->make('Unmarked', [Permission::SystemCallerAddressState], null, null, $this->people->person()->publicId());
        $sessions = DB::table('sessions')->count();

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers(more: [KeyOnlyCallerIdentifier::KEY_HEADER => $unmarked->text->text()]));

        $this->assertMarkMissing($response);
        $this->assertSame($sessions, DB::table('sessions')->count());
        $this->assertSame(0, DB::table('security_events')->where('subject', $unmarked->key->public_id)->count(), 'Nothing is counted against the key.');
    }

    public function test_a_marked_key_the_permission_function_says_does_not_hold_the_mark_is_answered_permission_missing(): void
    {
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        $this->app->instance(PermissionAnswer::class, new WithholdingPermissionAnswer($this->app->make(PermissionAnswer::class), Permission::SystemSignInPass));
        $this->app->forgetInstance(FirstPartyOnly::class);

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());

        $this->assertMarkMissing($response);
    }

    public function test_a_marked_key_whose_client_is_removed_is_answered_permission_missing(): void
    {
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        // Removing a client revokes its keys too; the client alone is revoked here, as between the two.
        $client = $this->frontend->client;
        DB::transaction(static function () use ($client): void {
            $client->revoked = true;
            $client->save();
        });

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());

        $this->assertMarkMissing($response);
    }

    public function test_the_caller_holding_the_mark_by_a_role_lends_it_to_no_key(): void
    {
        $admin = $this->callers->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Marked '.$this->frontend->key->public_id, new AreaLevels($levels), [Permission::SystemSignInPass]));
        $this->app->make(RoleGrantService::class)->give($admin['person'], $role, null, ActedBy::system());
        $unmarked = $this->app->make(IntegrationKeyService::class)->make('Unmarked', [Permission::SystemCallerAddressState], null, null, $admin['person']->publicId());

        $response = $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $this->frontend->headers(more: [
            KeyOnlyCallerIdentifier::KEY_HEADER => $unmarked->text->text(),
            ...$admin['headers'],
        ]));

        $this->assertMarkMissing($response);
    }

    public function test_the_mark_is_asked_of_the_key_alone_and_never_of_the_key_beside_the_persons_token(): void
    {
        $admin = $this->callers->admin();
        $this->app->make(SystemAdmins::class)->make($admin['person']);
        $handle = $this->frontends->signedInHandle($this->frontend, $admin['session']);
        $headers = $this->frontend->headers($handle, $admin['headers']);
        $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $headers)->assertStatus(200);
        $this->app->instance(PermissionAnswer::class, new WithholdingPermissionAnswer($this->app->make(PermissionAnswer::class), Permission::SystemSignInPass));
        $this->app->forgetInstance(FirstPartyOnly::class);

        $response = $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $headers);

        $this->assertMarkMissing($response);
    }

    public function test_a_call_that_states_no_address_of_the_person_is_malformed(): void
    {
        $headers = $this->frontend->headers();
        unset($headers[TrustedCallerAddress::STATED_ADDRESS_HEADER]);

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $headers);

        $response->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame([TrustedCallerAddress::STATED_ADDRESS_HEADER], array_keys((array) $response->json('error.fields')));
    }

    public function test_an_address_of_the_frontend_that_is_not_its_own_clients_is_malformed(): void
    {
        $other = $this->frontends->make();
        $headers = $this->frontend->headers();
        unset($headers[FirstPartyCall::ORIGIN_HEADER]);
        foreach ([
            'none' => $headers,
            'another client\'s' => $this->frontend->headers(more: [FirstPartyCall::ORIGIN_HEADER => $other->origin]),
            'with a path' => $this->frontend->headers(more: [FirstPartyCall::ORIGIN_HEADER => $this->frontend->origin.'/signIn/return']),
            'another port' => $this->frontend->headers(more: [FirstPartyCall::ORIGIN_HEADER => $this->frontend->origin.':8443']),
            'plain HTTP' => $this->frontend->headers(more: [FirstPartyCall::ORIGIN_HEADER => str_replace('https://', 'http://', $this->frontend->origin)]),
        ] as $what => $sent) {
            $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $sent);

            $response->assertStatus(400)->assertJsonPath('error.code', 'malformed');
            $this->assertSame([FirstPartyCall::ORIGIN_HEADER], array_keys((array) $response->json('error.fields')), "An address {$what} is refused.");
            $this->assertNull($response->headers->get(FirstPartyCall::HANDLE_HEADER));
        }
    }

    public function test_the_frontends_address_is_compared_in_canonical_form(): void
    {
        $shouted = str_replace('https://frontend', 'HTTPS://FRONTEND', $this->frontend->origin).':443';

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers(more: [FirstPartyCall::ORIGIN_HEADER => $shouted]));

        $response->assertStatus(200)->assertJsonPath('origin', $this->frontend->origin);
    }

    public function test_a_token_sent_with_an_operation_that_takes_the_key_alone_is_malformed(): void
    {
        $signedIn = $this->callers->signedIn();

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers(more: $signedIn['headers']));

        $response->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->assertSame(['Authorization'], array_keys((array) $response->json('error.fields')));
    }

    public function test_an_operation_for_a_signed_in_browser_passes_only_where_the_handle_is_signed_in_to_the_tokens_session(): void
    {
        $signedIn = $this->callers->signedIn();
        $elsewhere = $this->callers->signedIn();
        $signedInHandle = $this->frontends->signedInHandle($this->frontend, $signedIn['session']);
        $otherHandle = $this->frontends->signedInHandle($this->frontend, $elsewhere['session']);
        $notSignedIn = $this->frontends->handle($this->frontend);

        foreach (['not signed in' => $notSignedIn, 'signed in to another session' => $otherHandle, 'none' => null] as $what => $handle) {
            $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $this->frontend->headers($handle, $signedIn['headers']))
                ->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        }

        $passed = $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $this->frontend->headers($signedInHandle, $signedIn['headers']));

        $passed->assertStatus(200)->assertJsonPath('actorType', 'person')->assertJsonPath('vouchingKeyId', $this->frontend->key->public_id);
        $this->assertSame($signedInHandle, $this->handleOf($passed), 'A browser signed in keeps its handle.');
    }

    /**
     * Assert an answer is `permissionMissing` naming the mark.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function assertMarkMissing(TestResponse $response): void
    {
        $response->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemSignInPass->value);
    }
}
