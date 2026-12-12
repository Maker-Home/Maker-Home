<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorAgain;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\KeyOnlyCallerIdentifier;
use App\Support\RateLimits\RateLimitSettings;

/**
 * What the tag's two operations declare holds through the whole kernel (docs/design.md API-10, API-13,
 * SEC-17, SEC-21, SEC-62): only a frontend's marked key reaches them, and only for a browser signed in to
 * the very session the person's token names, so another person's token or another browser's handle
 * reaches nothing; a field neither declares is refused; and nothing either answers may be stored on the
 * way.
 */
final class AgainLayerTest extends AgainTestCase
{
    public function test_a_key_without_the_mark_and_a_call_with_no_key_reach_neither_operation(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $admin = $this->systemAdmin();
        $unmarked = $this->app->make(IntegrationKeyService::class)->make('Unmarked', [Permission::SystemCallerAddressState], null, null, $admin['person']->publicId());

        foreach ([self::BEGIN => null, self::GIVE => ['way' => 'authenticatorCode', 'answer' => '123456']] as $path => $body) {
            $this->callOperation('POST', $path, $body, $this->frontend->headers($browser['handle'], [...$browser['headers'], KeyOnlyCallerIdentifier::KEY_HEADER => $unmarked->text->text()]))
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');
            $this->callOperation('POST', $path, $body, $browser['headers'])
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'system.signIn.pass');
        }
    }

    public function test_another_persons_token_and_another_browsers_handle_are_answered_sign_in_needed_and_prove_nothing(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1000);
        $mine = $this->signedInWithApp(roleHolder: true);
        $theirs = $this->signedInWithApp(roleHolder: true);
        $notSignedIn = ['headers' => $mine['headers'], 'handle' => $this->frontends->handle($this->frontend)];
        $this->idleUntilPowersPause();
        $code = $this->nextCode($mine['secret']);

        foreach ([
            'their token with my handle' => ['headers' => $theirs['headers'], 'handle' => $mine['handle']],
            'my token with their handle' => ['headers' => $mine['headers'], 'handle' => $theirs['handle']],
            'my token with a handle signed in to nothing' => $notSignedIn,
        ] as $what => $browser) {
            $this->begin($browser)->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
            $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $code])->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        }

        $this->callOperation('GET', self::ROLES, headers: $mine['headers'])->assertStatus(403);
        $this->callOperation('GET', self::ROLES, headers: $theirs['headers'])->assertStatus(403);
        $this->give($mine, ['way' => 'authenticatorCode', 'answer' => $code])->assertStatus(204);
    }

    public function test_a_field_neither_operation_declares_is_refused_and_proves_nothing(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();

        $begun = $this->begin($browser, ['step' => 'signIn']);
        $given = $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->nextCode($browser['secret']), 'personId' => $browser['person']->public_id]);

        $begun->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['step'], array_keys((array) $begun->json('error.fields')));
        $given->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['personId'], array_keys((array) $given->json('error.fields')));
        $this->callOperation('GET', self::ROLES, headers: $browser['headers'])->assertStatus(403);
    }

    public function test_no_answer_may_be_stored_and_every_answer_carries_the_browsers_handle(): void
    {
        $browser = $this->signedInWithApp(roleHolder: true);
        $this->idleUntilPowersPause();

        foreach ([
            $this->begin($browser),
            $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->wrongCode($browser['secret'])]),
            $this->give($browser, ['way' => 'authenticatorCode', 'answer' => $this->nextCode($browser['secret'])]),
        ] as $response) {
            $this->assertSame('no-store', $response->headers->get('Cache-Control'));
            $this->assertNull($response->headers->get('Access-Control-Allow-Origin'), 'Never readable by any origin.');
            $this->assertSame($browser['handle'], $this->handleOf($response));
        }
    }
}
