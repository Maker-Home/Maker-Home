<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\KeptFields;
use App\Services\Admin\Reauthentications;
use App\Services\SignIn\SessionSignInStore;
use App\Support\SignIn\TokenGrant;
use Illuminate\Session\EncryptedStore;

/**
 * The dialog that confirms it is you as every admin screen uses it (App\Services\Admin\Reauthentications): an
 * answer counts only for the form that waits under its state, only until the reauthentication runs out, and only
 * once; and a form whose reauthentication the server could not take, because the browser was not signed in there,
 * is kept across a new sign-in for the same person.
 */
final class ReauthenticationFlowTest extends IntegrationScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    private const string PLUGIN_PATH = '/api/v1/plugins/PluginId00000000000001/disable';

    private const string FORM = '/admin/plugins/PluginId00000000000001/disable';

    private const string ANSWERS = '/api/v1/frontendReauthentications/'.self::REAUTHENTICATION_ID.'/answers';

    private const string END_SESSION = '/api/v1/frontendSignIns/signOuts';

    /** The sign-in session the admin's token belongs to, which signing out here ends first. */
    private const string TOKENS_SESSION = '/api/v1/people/AdminPersonId000000001/signInSessions/SignInSessionId0000001';

    public function test_a_reauthentication_that_has_run_out_is_not_found_and_sends_nothing(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $state = $this->askedState();

        $this->travel(11)->minutes();

        $this->post(self::FORM, $this->answered($state))->assertNotFound()->assertSee('data-testid="nothingWaits"', false);
        $this->assertCount(1, $this->api->callsTo('POST', self::PLUGIN_PATH));
        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
    }

    public function test_a_form_sent_with_its_state_and_no_answer_sends_nothing_and_draws_the_dialog_again(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->reauthenticationAddressAnswered();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $state = $this->askedState();

        $this->post(self::FORM, ['etag' => self::TAG, Reauthentications::STATE_FIELD => $state])->assertRedirect('/admin');

        $this->assertSame('Answer by one of the ways shown.', session(Reauthentications::DIALOG_KEY.'.error'));
        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
        $this->assertCount(1, $this->api->callsTo('POST', self::PLUGIN_PATH));
    }

    public function test_an_answer_that_asks_for_a_new_sign_in_ends_this_one_keeps_the_form_and_asks_a_new_reauthentication_once_the_person_is_back(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationBegunAndRefusedForANewSignIn();
        $this->from('/admin/plugins/PluginId00000000000001')->post(self::FORM, ['etag' => self::TAG]);
        $state = $this->askedState();
        $this->api->respond('DELETE', self::TOKENS_SESSION, 204, null);
        $this->api->respond('POST', self::END_SESSION, 204, null);

        $back = $this->post(self::FORM, $this->answered($state));

        $back->assertStatus(303);
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', (string) parse_url((string) $back->headers->get('Location'), PHP_URL_PATH).'?'.parse_url((string) $back->headers->get('Location'), PHP_URL_QUERY));
        $this->get('/admin')->assertRedirect();
        $this->assertCount(1, $this->api->callsTo('POST', self::PLUGIN_PATH), 'Nothing was sent.');
        $this->assertCount(1, $this->api->callsTo('POST', self::END_SESSION), 'The frontend\'s sign-in was ended at the API.');

        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('newToken', 'newRenewal', time() + 600))->toArray()]);
        $this->reauthenticationAddressAnswered();
        $this->api->respond('POST', self::PLUGIN_PATH, 409, self::refusal('stillDependedOn', 'This plugin is in use and cannot be disabled.'));
        $again = $this->get('/confirm/again');

        $again->assertRedirect('/admin/plugins/PluginId00000000000001');
        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(2, $begun);
        $this->assertSame(['operationId' => 'disablePlugin', 'pathParameters' => ['pluginId' => 'PluginId00000000000001']], $begun[1]['body']);
        $newState = $this->askedState();
        $this->assertNotSame($state, $newState);
        $this->sendAgainAfterTheReauthentication('POST', self::FORM);
        $this->assertCount(2, $this->api->callsTo('POST', self::PLUGIN_PATH), 'The form is sent again after the new sign-in.');
        $this->get('/confirm/again')->assertNotFound()->assertSee('data-testid="confirmAgain"', false);
    }

    public function test_a_reauthentication_the_server_will_not_begin_for_want_of_a_sign_in_ends_this_one_keeps_the_form_and_asks_the_reauthentication_once_the_person_is_back(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 401, self::refusal('signInNeeded', 'Sign in again to carry on.'));
        $this->api->respond('DELETE', self::TOKENS_SESSION, 204, null);
        $this->api->respond('POST', self::END_SESSION, 204, null);

        $sent = $this->from('/admin/plugins/PluginId00000000000001')->post(self::FORM, ['etag' => self::TAG]);

        $sent->assertStatus(303);
        $this->assertSame('/signIn?returnTo=%2Fconfirm%2Fagain', (string) parse_url((string) $sent->headers->get('Location'), PHP_URL_PATH).'?'.parse_url((string) $sent->headers->get('Location'), PHP_URL_QUERY));
        $this->assertNull(session(Reauthentications::DIALOG_KEY), 'No dialog is drawn for a reauthentication that was not begun.');
        $this->assertSame([], session(Reauthentications::AFTER_SIGN_IN_KEY.'.input'), 'The session entry holds none of the fields.');
        $this->assertSame(['etag' => self::TAG], app(KeptFields::class)->read((string) session(Reauthentications::AFTER_SIGN_IN_KEY.'.fieldsAt')), 'They are kept apart, for the form\'s own life.');
        $this->assertCount(1, $this->api->callsTo('POST', self::END_SESSION), 'The frontend\'s sign-in was ended at the API.');
        $this->get('/admin')->assertRedirect();

        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('newToken', 'newRenewal', time() + 600))->toArray()]);
        $this->reauthenticationAddressAnswered();
        $this->api->respond('POST', self::PLUGIN_PATH, 409, self::refusal('stillDependedOn', 'This plugin is in use and cannot be disabled.'));
        $this->get('/confirm/again')->assertRedirect('/admin/plugins/PluginId00000000000001');

        $begun = $this->api->callsTo('POST', '/api/v1/frontendReauthentications');
        $this->assertCount(2, $begun);
        $this->assertSame(['operationId' => 'disablePlugin', 'pathParameters' => ['pluginId' => 'PluginId00000000000001']], $begun[1]['body']);
        $this->sendAgainAfterTheReauthentication('POST', self::FORM);
        $this->assertCount(2, $this->api->callsTo('POST', self::PLUGIN_PATH), 'The form is sent again after the new sign-in.');
    }

    public function test_a_form_kept_across_a_new_sign_in_is_sent_for_nobody_but_the_person_who_sent_it(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationBegunAndRefusedForANewSignIn();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $this->api->respond('DELETE', self::TOKENS_SESSION, 204, null);
        $this->api->respond('POST', self::END_SESSION, 204, null);
        $this->post(self::FORM, $this->answered($this->askedState()))->assertStatus(303);

        $this->someoneElseSignsIn();

        $this->get('/confirm/again')->assertNotFound()->assertSee('data-testid="confirmAgain"', false);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_a_form_kept_across_a_new_sign_in_is_gone_from_the_store_at_its_end_though_its_page_is_never_opened(): void
    {
        config(['session.kept_forms' => sys_get_temp_dir().'/keptForms-'.bin2hex(random_bytes(6))]);
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationBegunAndRefusedForANewSignIn();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $this->api->respond('DELETE', self::TOKENS_SESSION, 204, null);
        $this->api->respond('POST', self::END_SESSION, 204, null);
        $this->post(self::FORM, $this->answered($this->askedState()))->assertStatus(303);
        $this->assertIsArray(session(Reauthentications::AFTER_SIGN_IN_KEY));
        $this->api->always('GET', '/api/v1/eventCategories', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/announcements', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/events', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/areaBusyTimes', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/mailingLists', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $this->get('/')->assertOk();
        $this->assertIsArray(session(Reauthentications::AFTER_SIGN_IN_KEY), 'It waits while its time runs.');
        $this->assertCount(1, glob(config('session.kept_forms').'/*') ?: []);
        $this->travel(11)->minutes();
        $this->get('/')->assertOk();
        $this->assertIsArray(session(Reauthentications::AFTER_SIGN_IN_KEY), 'It waits the time a new sign-in takes, past what was left of the refused reauthentication.');
        $this->travel(5)->minutes();
        $this->flushSession();
        $this->get('/')->assertOk();

        $this->assertSame([], glob(config('session.kept_forms').'/*') ?: [], 'Its fields are gone from the store at its end, on another browser\'s request.');
    }

    public function test_an_answer_is_marked_sent_in_the_store_before_the_form_is_sent(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $state = $this->askedState();
        $session = $this->app->make('session.store');
        $stored = null;
        $this->api->respond('POST', self::PLUGIN_PATH, 409, self::refusal('stillDependedOn', 'This plugin is in use and cannot be disabled.'));
        $this->assertInstanceOf(EncryptedStore::class, $session);
        $this->api->observe(static function (string $method, string $path) use ($session, &$stored): void {
            if ($method === 'POST' && $path === self::PLUGIN_PATH) {
                $stored = unserialize($session->getEncrypter()->decrypt((string) $session->getHandler()->read($session->getId())));
            }
        });

        $this->post(self::FORM, $this->answered($state))->assertRedirect();

        $this->assertIsArray($stored, 'The session was in the store when the form was sent.');
        $this->assertArrayHasKey($state, $stored['reauthentications']['sent'] ?? [], 'The store already says the answer was sent.');
        $this->assertArrayNotHasKey($state, $stored['reauthentications']['pending'] ?? [], 'The store no longer keeps the form.');
    }

    public function test_forms_kept_for_one_person_are_sent_for_nobody_else_signed_in_through_the_same_browser(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $waitingState = $this->askedState();

        $this->someoneElseSignsIn();

        $this->post(self::FORM, $this->answered($waitingState))->assertNotFound()->assertSee('data-testid="nothingWaits"', false);
        $this->get('/confirm/cancel?state='.urlencode($waitingState))->assertRedirect('/');
        $this->assertCount(1, $this->api->callsTo('POST', self::PLUGIN_PATH), 'Nothing more reached the API.');
        $this->assertSame([], $this->api->callsTo('POST', self::ANSWERS));
        $this->assertNotEmpty(session(Reauthentications::SESSION_KEY), 'The other person cannot cancel it either; it runs out on its own.');
    }

    public function test_a_refusal_after_the_reauthentication_goes_back_to_the_forms_page_in_the_apis_words_and_is_never_asked_again(): void
    {
        $this->holding(PermissionKey::SystemPluginEnable, PermissionKey::SystemPluginDisable, PermissionKey::SystemPluginEnable);
        $this->api->respond('POST', self::PLUGIN_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->post(self::FORM, ['etag' => self::TAG]);
        $this->api->respond('POST', self::PLUGIN_PATH, 409, self::refusal('stillDependedOn', 'This plugin is in use and cannot be disabled.'));

        $again = $this->sendAgainAfterTheReauthentication('POST', self::FORM);

        $again->assertRedirect('http://localhost/admin/plugins/PluginId00000000000001');
        $again->assertSessionHas('admin.refusal.code', 'stillDependedOn')->assertSessionHas('admin.refusal.message', 'This plugin is in use and cannot be disabled.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/frontendReauthentications'));
    }

    public function test_an_answer_for_a_page_with_a_state_of_another_shape_is_not_found(): void
    {
        $this->holding();

        $this->post('/confirm', [Reauthentications::STATE_FIELD => '../../admin', Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])->assertNotFound();
        $this->post('/confirm')->assertNotFound();
        $this->get('/confirm/again')->assertNotFound();
    }

    /**
     * The dialog's answer, with a code.
     *
     * @param  string  $state  The state it carries.
     * @return array<string, string>
     */
    private function answered(string $state): array
    {
        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
    }

    /**
     * Script the reauthentication begun for the dialog, and its answer refused because the browser is not signed in
     * at the server to the session that asked.
     */
    private function reauthenticationBegunAndRefusedForANewSignIn(): void
    {
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, [
            'id' => self::REAUTHENTICATION_ID,
            'etag' => '"r48ffd1a177850d8d87d1ea568419c365"', 'action' => 'Change a plugin.', 'records' => [], 'ways' => ['authenticatorCode'],
            'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes'),
        ]);
        $this->api->respond('POST', self::ANSWERS, 401, self::refusal('signInNeeded', 'Sign in again to carry on.'));
    }

    /**
     * Another person signs in through the same browser.
     */
    private function someoneElseSignsIn(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('anotherToken', 'anotherRenewal', time() + 600))->toArray()]);
        $this->api->always('GET', '/api/v1/tokens/current', 200, [
            'etag' => '"rf14f31df95ff391b68c026fc536107b1"',
            'person' => ['id' => 'SomeoneElseEntirely001', 'etag' => '"r98612a7870e2f38536495c44ab6d709a"', 'name' => 'Sample Person'], 'signInAddress' => null, 'grantedPermissions' => [], 'clientId' => 'FrontendClientId000001', 'personalTokenId' => null, 'scopes' => ['everything'],
            'issuedAt' => self::at('-1 minute'), 'expiresAt' => self::at('+9 minutes'), 'signInSessionId' => 'SignInSessionId0000002',
            'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesClasses' => false, 'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null,
        ]);
        // Each request to a real frontend is a process of its own; here the application, and the
        // controllers its routes keep, last from one request to the next, so what they hold of the person
        // before is let go.
        $this->app->forgetScopedInstances();
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }
}
