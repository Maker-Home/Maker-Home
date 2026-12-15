<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Keys\ShowNewIntegrationKey;
use App\Support\Kit\NoPermission;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\MemoryLogger;

/**
 * The mark of a first-party frontend on the admin screens for integration keys (docs/design.md API-13,
 * API-17, API-22): a key that signs people in says so, with the client it serves, on the list and on its
 * page; the form that makes a key says what the mark lets a key do before it offers it, offers it only
 * beside a registered client, and sends the client chosen; the API's refusal of a mark and a client that
 * do not go together comes back to the client's field.
 */
final class KeysMarkScreensTest extends AdminScreenTestCase
{
    use PermissionsFormAssertions;

    /** A key's value as the API makes one. */
    private const string SECRET = 'mhk_pubfront_s3cretValueShownOnceAndNeverAgain';

    /** What a frontend's key that signs people in is given. */
    private const array MARKED = ['system.callerAddress.state', 'system.signIn.pass'];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list(array_map(static fn (PermissionKey $permission): array => A::personPermission($permission->value), PermissionKey::cases())));
    }

    public function test_the_list_says_which_keys_sign_people_in_and_names_the_client_each_serves(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.client.view']);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([
            self::markedKey('front', 'Frontend', 'web'),
            A::integrationKey('door', 'Door reader', ['system.role.view']),
        ]));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('web', 'Members site'), A::client('app', 'Phone app')]));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Signs people in', 'Frontend', 'data-testid="keySignsPeopleIn"', 'href="http://localhost/admin/clients/'.A::id('web').'">Members site</a>', 'Door reader', 'No'], false);
        $page->assertDontSee('Phone app');
        $this->assertSame('200', $this->api->callsTo('GET', '/api/v1/clients')[0]['query']['limit']);
    }

    public function test_a_list_with_no_key_that_serves_a_client_asks_for_no_clients(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader', ['system.role.view'])]));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertDontSee('data-testid="keySignsPeopleIn"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/clients'));
    }

    public function test_a_client_the_caller_may_not_list_is_shown_by_its_id(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([self::markedKey('front', 'Frontend', 'web')]));
        $this->api->respond('GET', '/api/v1/clients', 403, A::refusal('permissionMissing', 'You may not see the clients.', permission: 'system.client.view'));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keySignsPeopleIn"', false)->assertSee('the client <code>'.A::id('web').'</code>', false);
        $page->assertDontSee('You may not see the clients.')->assertDontSee('/admin/clients/'.A::id('web'), false);
    }

    public function test_a_key_that_signs_people_in_says_so_on_its_page_with_its_client(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.client.view']);
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, self::markedKey('front', 'Frontend', 'web'));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('web', 'Members site')]));
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));

        $marked = $this->get('/admin/keys/'.A::id('front'));
        $other = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($marked);
        $marked->assertSeeInOrder(['data-testid="keySignIn"', 'Signs people in', 'Members site', 'data-testid="keySignInHint"', 'sees every password and code typed there'], false);
        $other->assertOk()->assertDontSee('data-testid="keySignsPeopleIn"', false)->assertDontSee('data-testid="keySignInHint"', false);
        $this->assertMatchesRegularExpression('#data-testid="keySignIn">\s*No\s*</dd>#', (string) $other->getContent());
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/clients'), 'A key that serves no client asks for no clients.');
    }

    public function test_this_sites_own_key_that_signs_people_in_names_the_command_that_makes_its_replacement_for_its_client(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, ['publicId' => 'testFront'] + self::markedKey('front', 'Frontend', 'web'));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('web', 'Members site')]));

        $page = $this->get('/admin/keys/'.A::id('front'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="ownKeyRevokeWarning"', false)->assertSee('nobody can sign in to this site without it');
        $page->assertSee('creates a new key for it on the server')->assertDontSee('mh client');
    }

    public function test_the_new_key_form_offers_the_mark_once_under_system_and_says_what_it_lets_a_key_do_beside_the_clients(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('web', 'Members site'), A::client('app', 'Phone app')]));

        $page = $this->get('/admin/keys/new');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        $boxes = self::permissionBoxes($html);
        $this->assertNull($boxes['system.signIn.pass']['withheld']);
        $this->assertNull($boxes['system.callerAddress.state']['withheld']);
        $this->assertSame(1, substr_count($html, 'value="system.signIn.pass"'), 'The mark is offered once.');
        $page->assertSeeInOrder([
            'data-testid="keyPermissionsGrid"', 'value="system.signIn.pass"',
            'data-testid="keyMark"', 'data-testid="keyMarkWarning"', 'This is for a site that shows its own sign-in page.',
            'name="clientId"', 'None: this key signs nobody in', 'value="'.A::id('web').'"', 'Members site', 'Phone app',
        ], false);
    }

    public function test_the_mark_is_drawn_disabled_with_its_words_where_no_client_is_registered_or_the_caller_may_not_list_them(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/clients', 403, A::refusal('permissionMissing', 'You may not see the clients.', permission: 'system.client.view'));

        $none = $this->get('/admin/keys/new');
        $refused = $this->get('/admin/keys/new');

        self::assertAdminPage($none);
        $none->assertSee('This is for a site that shows its own sign-in page.')->assertSee('No app is registered yet.')->assertSee('href="http://localhost/admin/clients/new"', false);
        $this->assertSame(ShowNewIntegrationKey::NO_CLIENT, self::permissionBoxes((string) $none->getContent())['system.signIn.pass']['withheld']);
        $none->assertDontSee('name="clientId"', false);
        self::assertAdminPage($refused);
        $this->assertSame(NoPermission::WORDS, self::permissionBoxes((string) $refused->getContent())['system.signIn.pass']['withheld']);
        $refused->assertSee('You do not have permission to see the apps');
        $this->assertMatchesRegularExpression('#name="clientId"[^>]*disabled#', (string) $refused->getContent(), 'The choice of the app is drawn disabled, so nothing is sent.');
        $refused->assertDontSee('You may not see the clients.');
        $this->assertMatchesRegularExpression('/<select class="form-select" id="keyClient" name="clientId"[^>]*data-testid="keyClient" disabled/', (string) $refused->getContent());
        $refused->assertSee('<div class="form-hint" id="keyClient-hint">'.NoPermission::WORDS.'</div>', false);
    }

    public function test_making_a_key_that_signs_people_in_sends_its_client_through_the_reauthentication_and_shows_its_value_once(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $input = ['name' => 'Frontend', 'permissions' => self::MARKED, 'clientId' => A::id('web'), 'expiresAt' => '', 'heartbeatIntervalSeconds' => ''];

        $response = $this->sendThroughReauthentication('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => self::markedKey('front', 'Frontend', 'web'), 'key' => self::SECRET, 'serverUrl' => 'https://server.example', 'serverCertificateFingerprint' => null, 'send' => null, 'qrCode' => '<svg></svg>', 'etag' => '"r83ec8010b9a1493ea4d26cdc3a484940"'], '/admin/keys/new', 'POST', '/admin/keys/new', $input, 'makeIntegrationKey', []);

        self::assertAdminPage($response, 201);
        $response->assertSee('value="'.self::SECRET.'"', false);
        $this->assertSame(['name' => 'Frontend', 'permissions' => self::MARKED, 'clientId' => A::id('web')], $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
    }

    public function test_a_key_made_with_no_client_chosen_sends_no_client(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader', ['system.role.view']), 'key' => self::SECRET, 'serverUrl' => 'https://server.example', 'serverCertificateFingerprint' => null, 'send' => null, 'qrCode' => '<svg></svg>', 'etag' => '"r83ec8010b9a1493ea4d26cdc3a484940"']);

        $this->from('/admin/keys/new')->post('/admin/keys/new', ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'clientId' => '', 'expiresAt' => '', 'heartbeatIntervalSeconds' => ''])->assertCreated();

        $this->assertSame(['name' => 'Door reader', 'permissions' => ['system.role.view']], $this->api->callsTo('POST', '/api/v1/integrationKeys')[0]['body']);
    }

    public function test_a_mark_with_no_client_comes_back_to_the_clients_field_in_the_apis_words(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('POST', '/api/v1/integrationKeys', 400, A::refusal('invalidArgument', 'The key could not be created as sent.', ['clientId' => 'A key that passes on sign-ins names the client it serves.']));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('web', 'Members site')]));

        $response = $this->from('/admin/keys/new')->post('/admin/keys/new', ['name' => 'Frontend', 'permissions' => self::MARKED, 'clientId' => '', 'expiresAt' => '', 'heartbeatIntervalSeconds' => '']);

        $this->assertBackWithRefusal($response, '/admin/keys/new', 'A key that passes on sign-ins names the client it serves.', 'keyClient');
        $this->assertSame(['name' => 'Frontend', 'permissions' => self::MARKED], $this->api->callsTo('POST', '/api/v1/integrationKeys')[0]['body']);
    }

    public function test_a_client_the_api_does_not_know_comes_back_with_the_choice_kept(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->respond('POST', '/api/v1/integrationKeys', 422, A::refusal('unknownReference', 'There is no registered client with that id.', ['clientId' => 'No such client.']));
        $this->api->respond('GET', '/api/v1/clients', 200, A::list([A::client('web', 'Members site'), A::client('app', 'Phone app')]));

        $response = $this->from('/admin/keys/new')->post('/admin/keys/new', ['name' => 'Frontend', 'permissions' => self::MARKED, 'clientId' => A::id('app'), 'expiresAt' => '', 'heartbeatIntervalSeconds' => '']);

        $response->assertRedirect('/admin/keys/new');
        $page = $this->get('/admin/keys/new');
        $page->assertSee('No such client.');
        $this->assertMatchesRegularExpression('#<option value="'.A::id('app').'"\s+selected#', (string) $page->getContent());
        $this->assertTrue(self::permissionBoxes((string) $page->getContent())['system.signIn.pass']['checked']);
    }

    /**
     * A frontend's key that signs people in, for a client.
     *
     * @return array<string, mixed>
     */
    private static function markedKey(string $word, string $name, string $clientWord): array
    {
        return ['type' => 'frontend', 'firstParty' => true, 'clientId' => A::id($clientWord)] + A::integrationKey($word, $name, self::MARKED);
    }
}
