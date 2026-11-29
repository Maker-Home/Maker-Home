<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Keys\ShowIntegrationKey;
use App\Services\Admin\AdminFeedback;
use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\PermissionsFormAssertions;
use Tests\Support\MemoryLogger;

/**
 * The admin screens for integration keys (docs/design.md API-22, PRM-12, INT-14, SEC-60): the list and its
 * filters, making a key with its value shown once and kept nowhere, changing, revoking and replacing a
 * key, the networks a key may be used from on its forms and its page, a key tied to a piece of hardware
 * changed as any key, the API's refusals in its words, and the screens not offered to a person who may not
 * view keys.
 */
final class KeysScreensTest extends AdminScreenTestCase
{
    use PermissionsFormAssertions;

    /** A key's value as the API makes one. */
    private const string SECRET = 'mhk_pubkey_s3cretValueShownOnceAndNeverAgain';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/clients', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list(array_map(static fn (PermissionKey $permission): array => A::personPermission($permission->value), PermissionKey::cases())));
    }

    public function test_the_keys_are_listed_with_their_state_and_filtered_as_the_api_filters(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([
            A::integrationKey('front', 'Frontend', quiet: false),
            A::integrationKey('door', 'Door reader', ['system.role.view'], quiet: true),
            A::integrationKey('old', 'Old script', revokedAt: A::MOMENT),
        ], 'more'));

        $page = $this->get('/admin/keys?quiet=yes&revoked=no');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'API keys');
        $page->assertSeeInOrder(['Frontend', 'Active', 'Door reader', 'Gone quiet', 'Old script', 'Revoked']);
        $this->assertSame(['quiet' => 'true', 'revoked' => 'false'], array_intersect_key($this->api->callsTo('GET', '/api/v1/integrationKeys')[0]['query'], ['quiet' => 1, 'revoked' => 1]));
        $page->assertSee('rel="next"', false);
    }

    public function test_a_key_is_shown_as_it_stands_and_the_list_asks_for_the_keys_that_read_personal_data_or_outlived_their_maker(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([
            ['state' => 'ended', 'quiet' => true, 'readsPersonalData' => true] + A::integrationKey('past', 'Past its end', ['members.person.identify', 'members.personList.view']),
        ]));

        $page = $this->get('/admin/keys?readsPersonalData=yes&outlivesMaker=no');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyState">Expired</span>', false)->assertDontSee('data-testid="keyState">Gone quiet', false)->assertDontSee('data-testid="keyState">Working', false);
        $this->assertSame(['readsPersonalData' => 'true', 'outlivesMaker' => 'false'], array_intersect_key($this->api->callsTo('GET', '/api/v1/integrationKeys')[0]['query'], ['readsPersonalData' => 1, 'outlivesMaker' => 1]));
        $html = (string) $page->getContent();
        $form = self::between($html, '<form method="get" action="http://localhost/admin/keys"', '</form>');
        $this->assertMatchesRegularExpression('#data-testid="pill-readsPersonalData".*?>Can see personal data: Yes<#s', $form, 'A chosen filter is drawn as its pill, set.');
        $this->assertMatchesRegularExpression('#data-testid="pill-outlivesMaker".*?>Maker can no longer back it: No<#s', $form);
        foreach (['revoked' => 'Revoked', 'quiet' => 'Stopped checking in'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertStringNotContainsString('data-testid="keyFilters"', $html, 'The bar stands in place of the old links.');
        $page->assertDontSee('<select', false);
    }

    public function test_a_key_that_has_outlived_its_maker_shows_what_it_holds_now(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['permissionsHeld' => ['system.role.view'], 'outlivesMaker' => true, 'readsPersonalData' => true]
            + A::integrationKey('door', 'Door reader', ['system.role.view', 'members.person.identify', 'members.personList.view']));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyState">Has fewer permissions than it was given</span>', false)->assertDontSee('data-testid="keyState">Working', false)->assertSee('data-testid="keyOutlivesMaker"', false)->assertSee('data-testid="keyReadsPersonalData"', false);
        $page->assertSee('data-testid="keyGiven-members-personList-viewAside">Not usable now<', false)->assertDontSee('data-testid="keyGiven-system-role-viewAside"', false);
        $page->assertSee('mh-perms__mark--unusable', false)->assertDontSee('data-testid="keyGivenAdvanced"', false);
    }

    public function test_a_working_key_reads_what_it_holds_now_before_whether_it_has_gone_quiet(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([
            ['permissionsHeld' => [], 'quiet' => true] + A::integrationKey('none', 'Holds none', ['system.role.view']),
            ['permissionsHeld' => ['system.role.view'], 'quiet' => true] + A::integrationKey('less', 'Holds some', ['system.role.view', 'members.person.identify', 'members.personList.view']),
            A::integrationKey('all', 'Holds all', ['system.role.view', 'members.person.identify', 'members.personList.view']),
        ]));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Holds none', 'Has no permissions now', 'Holds some', 'Has fewer permissions than it was given', 'Holds all', 'Active']);
        $page->assertDontSee('data-testid="keyState">Works', false)->assertDontSee('data-testid="keyState">Gone quiet', false);
    }

    public function test_a_key_past_its_end_is_offered_no_replacement_and_no_change_and_says_a_new_key_is_made_instead(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('past'), 200, ['state' => 'ended', 'expiresAt' => A::MOMENT, 'permissionsHeld' => []] + A::integrationKey('past', 'Past its end'));

        $page = $this->get('/admin/keys/'.A::id('past'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyState">Expired</span>', false)->assertSee('data-testid="keyEndedHint"', false)->assertSee('Create a new key instead.');
        $page->assertDontSee('Replace the key')->assertDontSee('id="replaceKey"', false)->assertDontSee('data-testid="changeKey"', false);
        $page->assertSee('Revoke the key');
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('past'), 200, ['state' => 'ended', 'expiresAt' => A::MOMENT, 'permissionsHeld' => []] + A::integrationKey('past', 'Past its end'));
        $this->get('/admin/keys/'.A::id('past').'/edit')->assertStatus(303)->assertRedirect('/admin/keys/'.A::id('past'));
    }

    public function test_a_revoked_key_is_offered_nothing_to_do(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('old'), 200, A::integrationKey('old', 'Old script', revokedAt: A::MOMENT));

        $page = $this->get('/admin/keys/'.A::id('old'));

        self::assertAdminPage($page);
        $page->assertDontSee('Replace the key')->assertDontSee('Revoke the key')->assertDontSee('data-testid="changeKey"', false);
    }

    public function test_this_sites_own_key_says_in_the_page_and_both_dialogs_that_replacing_or_revoking_it_stops_the_site(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, ['publicId' => 'testFront'] + A::integrationKey('front', 'Frontend'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));

        $own = $this->get('/admin/keys/'.A::id('front'));
        $other = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($own);
        $own->assertSee('data-testid="ownKey"', false)->assertSee('data-testid="ownKeyRevokeWarning"', false)->assertSee('data-testid="ownKeyReplaceWarning"', false);
        $own->assertSee('creates a new key for it on the server')->assertSee('gives the site the new value and restarts it')->assertSee('The install guide says how.');
        $own->assertDontSee('mh client')->assertDontSee('MH_FRONTEND_KEY');
        $other->assertOk()->assertDontSee('data-testid="ownKey', false);
    }

    public function test_a_key_lists_its_unusual_uses_as_the_api_answers_them(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['unusualUses' => [
            ['type' => 'newAddress', 'address' => '203.0.113.7', 'day' => null, 'at' => '2030-01-14T22:00:00Z'],
            ['type' => 'unusualVolume', 'address' => null, 'day' => '2030-01-12', 'at' => '2030-01-13T00:05:00Z'],
        ]] + A::integrationKey('door', 'Door reader'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('calm'), 200, A::integrationKey('calm', 'Calm key'));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Unusual activity', 'Used from a new IP address', '203.0.113.7', '14 Jan 2030, 22:00 UTC', 'Used far more than usual', 'Sat 12 Jan 2030', '13 Jan 2030, 00:05 UTC']);
        $this->get('/admin/keys/'.A::id('calm'))->assertSee('No unusual activity recently.');
    }

    public function test_a_person_who_may_not_view_keys_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 403, A::refusal('permissionMissing', 'You may not see the keys.', permission: 'system.integrationKey.view'));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page, 403);
        self::assertMenuDisables($page, 'API keys');
        $page->assertSeeInOrder(['You may not see the keys.', 'The permission missing is <code>system.integrationKey.view</code>. A system admin can give you a role that has it.'], false);
        $page->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_a_form_refused_for_a_missing_permission_names_the_permission_under_the_apis_words(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $keyId = A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 403, A::refusal('permissionMissing', 'You may not change keys.', permission: 'system.integrationKey.manage'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));

        $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG])->assertRedirect('/admin/keys/'.$keyId.'/edit');

        $page = $this->get('/admin/keys/'.$keyId.'/edit');
        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="refusal"', 'You may not change keys.', 'data-testid="refusalPermission"', '<code>system.integrationKey.manage</code>'], false);
    }

    public function test_a_refusal_that_is_not_for_a_missing_permission_names_no_permission(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('other'), 404, A::refusal('notFound', 'There is no such key.'));

        $this->get('/admin/keys/'.A::id('other'))->assertSee('There is no such key.')->assertDontSee('data-testid="refusalPermission"', false);
    }

    public function test_the_new_key_form_offers_every_permission_a_role_gives_by_its_words_and_says_what_a_key_can_do(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);

        $page = $this->get('/admin/keys/new');

        self::assertAdminPage($page);
        $html = (string) $page->getContent();
        self::assertEveryBoxIsAPermissionByItsWords($html, self::givableKeys());
        $this->assertStringNotContainsString('value="members.person.mine.view"', $html);
        $this->assertStringNotContainsString('data-testid="keyPermissionsGridAdvanced"', $html, 'A key holds nothing built in.');
        $page->assertSee('<div class="form-hint mb-2" id="keyPermissionsHint">'.e('A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.').'</div>', false);
        $page->assertSee('<div class="form-hint" id="keyExpiresAt-hint">Leave empty for no expiration. A key that can see personal data needs an expiration date. The time is local time.</div>', false);
        $page->assertSee('min="30" max="31536000"', false)->assertSee('maxlength="100"', false)->assertDontSee('min="1"', false);
    }

    public function test_a_permission_the_makers_roles_do_not_give_for_every_record_is_drawn_disabled_with_its_words_and_never_sent(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $limited = ['etag' => '"r0d27039aeb268d1435ffcf59fe2d365f"', ...A::personPermission('members.personList.view'), 'limitedTo' => [['type' => 'area', 'recordId' => A::id('woodshop')]]];
        $byStanding = ['etag' => '"r2e3ae464646d2da613d6e8bb0f2c57aa"', ...A::personPermission('members.secondFactor.reset'), 'roles' => [], 'heldInGoodStanding' => true];
        $this->api->answer('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list([A::personPermission('system.role.view'), $limited, $byStanding]));

        $boxes = self::permissionBoxes((string) $this->get('/admin/keys/new')->assertOk()->getContent());

        $this->assertNull($boxes['system.role.view']['withheld']);
        foreach (['members.personList.view', 'members.secondFactor.reset', 'events.event.publish', 'system.globalAdmin'] as $notGiven) {
            $this->assertSame('Your roles don\'t give you this.', $boxes[$notGiven]['withheld'], $notGiven.' is drawn disabled with its words.');
        }

        $again = (string) $this->withSession(['_old_input' => ['permissions' => ['system.role.view', 'events.event.publish']]])->get('/admin/keys/new')->assertOk()->getContent();
        $boxes = self::permissionBoxes($again);
        $this->assertTrue($boxes['system.role.view']['checked'], 'What was ticked and may be given comes back ticked.');
        $this->assertFalse($boxes['events.event.publish']['checked'], 'What the maker lacks does not come back ticked after a refusal.');
        $this->assertDoesNotMatchRegularExpression('/<input type="hidden" name="permissions\[\]" value="events\.event\.publish"/', $again, 'Nor is it kept in a hidden field, so it is never sent.');
    }

    /**
     * The API's refusals of what a key is given: each code, its words, the field it names with that
     * field's words, and the id of the place under the field they are drawn in.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public static function keyGrantRefusals(): array
    {
        return [
            'a permission not held' => ['permissionNotHeld', 'An API key cannot be given a permission you do not have.', 'permissions', 'You do not have members.person.list.', 'keyPermissionsError'],
            'the export permission needed' => ['exportPermissionNeeded', 'An API key that reads personal data needs the permission to export personal data.', 'permissions', 'This needs the permission to export personal data.', 'keyPermissionsError'],
            'an end needed' => ['endDateNeeded', 'An API key that reads personal data needs an expiration date.', 'expiresAt', 'Give the key an end.', 'keyExpiresAt-error'],
        ];
    }

    #[DataProvider('keyGrantRefusals')]
    public function test_each_refusal_of_what_a_key_is_given_is_drawn_beside_the_field_it_names(string $code, string $message, string $field, string $words, string $id): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 422, A::refusal($code, $message, [$field => $words]));

        $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Export', 'permissions' => ['members.person.identify', 'members.personList.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => ''])->assertRedirect('/admin/keys/new');
        $page = (string) $this->get('/admin/keys/new')->assertOk()->getContent();

        $this->assertStringContainsString($message, $page);
        $this->assertMatchesRegularExpression('#<div class="invalid-feedback(?: d-block)?" id="'.$id.'">'.preg_quote(e($words), '#').'</div>#', $page, 'The refusal is drawn beside its field.');
    }

    public function test_replacing_a_key_says_what_a_key_can_do(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));

        $page = $this->get('/admin/keys/'.A::id('door'))->assertOk();

        $page->assertSeeInOrder(['data-testid="replaceKey"', 'The old value stops working immediately.', 'data-testid="replaceKeyWords">'.e('A key can do whatever its permissions allow, payments included, except make tokens or keys. You can give it only permissions you have.').'</p>'], false);
    }

    public function test_making_a_key_asks_for_a_reauthentication_and_shows_its_value_once_and_keeps_it_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $input = ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => '300'];

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverAddress' => 'https://server.example', 'qrCode' => '<svg></svg>', 'etag' => '"rb216b6e93dfc75bf33f2d51ac354836e"'], '/admin/keys/new', 'POST', '/admin/keys', $input, 'makeIntegrationKey', []);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('value="'.self::SECRET.'"', false)->assertSee('shown this once');
        $this->assertSame(['name' => 'Door reader', 'permissions' => ['system.role.view'], 'heartbeatIntervalSeconds' => 300], $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));
        $this->get('/admin/keys/'.A::id('door'))->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_a_key_the_api_refuses_comes_back_to_its_form_with_the_field_marked(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 422, A::refusal('endDateNeeded', 'A key that reads personal data carries an end date.', ['expiresAt' => 'Give the key an end.']));

        $answer = $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Export', 'permissions' => ['members.person.identify', 'members.personList.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => '']);

        $this->assertBackWithRefusal($answer, '/admin/keys/new', 'A key that reads personal data carries an end date.', 'keyExpiresAt');
        $this->assertSame(['name' => 'Export', 'permissions' => ['members.person.identify', 'members.personList.view']], $this->api->callsTo('POST', '/api/v1/integrationKeys')[0]['body']);
    }

    public function test_a_number_of_seconds_that_is_not_one_is_marked_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);

        $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Door', 'permissions' => [], 'heartbeatIntervalSeconds' => 'often'])
            ->assertRedirect('/admin/keys/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/integrationKeys'));
    }

    public function test_a_key_shows_what_it_holds_and_its_value_never(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace', 'members.person.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader', ['system.role.view', 'members.person.identify', 'members.personList.view']));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSee('pubdoor')->assertSee('data-testid="keyGivenPermissions"', false)->assertDontSee('Not usable now');
        $this->assertSame([], self::permissionBoxes((string) $page->getContent()));
        $page->assertSee('Revoke the key')->assertSee('Replace the key');
        $page->assertSee('<a class="btn btn-outline-primary" href="http://localhost/admin/keys/'.A::id('door').'/edit" data-mh-modal data-mh-target="'.ShowIntegrationKey::PARTS.'" data-testid="changeKey">Edit</a>', false);
        $page->assertSee('href="http://localhost/admin/people/'.A::id('maker').'">Sample Maker</a>', false);
        $page->assertSee('The expiration cannot be changed.');
    }

    public function test_a_person_who_may_only_view_keys_is_drawn_changing_replacing_and_revoking_disabled(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader')]));

        $page = $this->get('/admin/keys/'.A::id('door'));
        $list = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertSee('Door reader')->assertDontSee(' id="revokeKey"', false)->assertDontSee(' id="replaceKey"', false)->assertDontSee('/admin/keys/'.A::id('door').'/edit', false);
        foreach (['changeKey', 'replaceKey', 'revokeKey'] as $control) {
            $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="'.$control.'">/', (string) $page->getContent());
        }
        self::assertAdminPage($list);
        $list->assertSee('Door reader')->assertDontSee('href="http://localhost/admin/keys/new"', false);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="newKey">New key/', (string) $list->getContent());
    }

    public function test_the_pages_of_the_keys_drawn_with_the_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/keys', [PermissionKey::SystemIntegrationKeyView], function (): void {
            $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([]));
            $this->api->fallback('GET', '/api/v1/personalTokens', 200, A::list([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/keys/'.A::id('door'), [PermissionKey::SystemIntegrationKeyView], function (): void {
            $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));
        });
    }

    public function test_the_form_that_changes_a_key_holds_its_name_and_how_often_it_calls(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['heartbeatIntervalSeconds' => 300] + A::integrationKey('door', 'Door reader'));

        $page = $this->get('/admin/keys/'.A::id('door').'/edit');

        self::assertAdminPage($page);
        $page->assertSee('data-mh-modal-body', false)->assertSee('name="_method" value="PATCH"', false);
        $page->assertSee('value="Door reader" maxlength="100" required', false)->assertSee('min="30" max="31536000"', false)->assertSee('value="300"', false);
        $page->assertDontSee('name="permissions[]"', false)->assertDontSee('name="expiresAt"', false);
    }

    public function test_a_key_whose_catalogue_cannot_be_read_says_how_many_permissions_it_was_given(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader', ['system.role.view', 'members.person.view']));
        $this->api->answer('GET', '/api/v1/permissions', 403, A::refusal('permissionMissing', 'You may not read the permissions.'));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyPermissionsHeld">2<', false)->assertDontSee('system.role.view')->assertDontSee('You may not read the permissions.');
    }

    public function test_a_key_whose_maker_the_caller_may_not_read_names_nobody(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['madeBy' => null] + A::integrationKey('door', 'Door reader'));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSee('Someone whose name you may not see')->assertDontSee('There is no such person.')->assertDontSee('/admin/people/'.A::id('maker'), false);
    }

    public function test_a_key_the_api_does_not_find_is_not_found(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('other'), 404, A::refusal('notFound', 'There is no such key.'));

        self::assertAdminPage($this->get('/admin/keys/'.A::id('other'))->assertSee('There is no such key.'), 404);
    }

    public function test_changing_a_key_sends_its_name_and_an_empty_expectation_as_none(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));

        $this->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG])
            ->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'The key was changed.');
        $this->assertSame(['name' => 'Front door', 'heartbeatIntervalSeconds' => null], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['body']);
    }

    public function test_revoking_a_key_asks_for_a_reauthentication_when_the_api_wants_one(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');

        $answer = $this->sendThroughReauthentication('DELETE', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'), '/admin/keys/'.$keyId, 'DELETE', '/admin/keys/'.$keyId, ['etag' => self::SAMPLE_TAG], 'revokeIntegrationKey', ['integrationKeyId' => $keyId]);

        $answer->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'The key was revoked. It no longer works.');
    }

    public function test_replacing_a_key_shows_the_new_value_once(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');

        $answer = $this->sendThroughReauthentication('POST', '/api/v1/integrationKeys/'.$keyId.'/replace', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverAddress' => 'https://server.example', 'qrCode' => '<svg></svg>', 'etag' => '"rb216b6e93dfc75bf33f2d51ac354836e"'], '/admin/keys/'.$keyId, 'POST', '/admin/keys/'.$keyId.'/replacements', [], 'replaceIntegrationKey', ['integrationKeyId' => $keyId]);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('The key was replaced')->assertSee('value="'.self::SECRET.'"', false);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
    }

    public function test_a_replacement_the_api_refuses_is_shown_in_its_words(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');
        $this->api->answer('POST', '/api/v1/integrationKeys/'.$keyId.'/replace', 422, A::refusal('permissionNotHeld', 'You do not hold every permission this key holds.'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));

        $this->assertBackWithRefusal($this->from('/admin/keys/'.$keyId)->post('/admin/keys/'.$keyId.'/replacements'), '/admin/keys/'.$keyId, 'You do not hold every permission this key holds.');
    }

    public function test_a_new_key_sends_the_networks_given_and_none_where_both_are_left_blank(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $made = ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverAddress' => 'https://server.example', 'qrCode' => '<svg></svg>', 'etag' => '"rb216b6e93dfc75bf33f2d51ac354836e"'];
        $this->api->answer('POST', '/api/v1/integrationKeys', 201, $made);

        $form = $this->get('/admin/keys/new')->assertOk();
        $form->assertSeeInOrder(['Allowed networks', 'Building network', 'IP addresses or ranges, one per line', 'Any network']);
        $this->post('/admin/keys', ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'buildingNetwork' => '1', 'ranges' => " 203.0.113.7\r\n\r\n2001:db8::/32 "])->assertStatus(201);
        $this->post('/admin/keys', ['name' => 'Script', 'permissions' => ['system.role.view'], 'ranges' => ''])->assertStatus(201);

        $sent = $this->api->callsTo('POST', '/api/v1/integrationKeys');
        $this->assertSame(['buildingNetwork' => true, 'ranges' => ['203.0.113.7', '2001:db8::/32']], $sent[0]['body']['allowedNetworks'] ?? null);
        $this->assertIsArray($sent[1]['body']);
        $this->assertArrayNotHasKey('allowedNetworks', $sent[1]['body'], 'Both left blank, the key is used from any network.');
    }

    public function test_a_range_the_api_refuses_by_its_place_is_drawn_beside_the_box_of_ranges(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 400, A::refusal('malformed', 'Some of what was sent is not right.', ['allowedNetworks.ranges.1' => 'This is not an IP address or a range.']));

        $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'ranges' => "203.0.113.7\nnowhere"])->assertRedirect('/admin/keys/new');
        $form = $this->get('/admin/keys/new')->assertOk();

        $form->assertSee('<div>Line 2: This is not an IP address or a range.</div>', false)->assertSee('is-invalid" id="keyRanges"', false);
        $form->assertSee(">203.0.113.7\nnowhere</textarea>", false);
    }

    public function test_editing_a_keys_networks_sets_them_clears_them_and_calls_nothing_for_them_left_as_they_were(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');
        $building = ['buildingNetwork' => true, 'ranges' => []];
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, ['allowedNetworks' => $building] + A::integrationKey('door', 'Door reader'));

        $form = $this->get('/admin/keys/'.$keyId.'/edit')->assertOk();

        $form->assertSee('name="buildingNetwork" value="1" checked', false)->assertSee('<input type="hidden" name="drawnBuildingNetwork" value="1">', false);
        $this->api->answer('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 200, ['etag' => '"r11111111111111111111111111111111"', 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + A::integrationKey('door', 'Door reader'));
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));
        $this->patch('/admin/keys/'.$keyId, ['name' => 'Door reader', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG, 'drawnBuildingNetwork' => '1', 'drawnRanges' => '', 'buildingNetwork' => '1', 'ranges' => '198.51.100.0/24'])
            ->assertRedirect('/admin/keys/'.$keyId);
        $set = $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks');
        $this->assertSame(['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']], $set[0]['body']);
        $this->assertSame(self::SAMPLE_TAG, $set[0]['headers']['If-Match'] ?? null, 'The networks go with the tag the form was drawn with.');
        $this->assertSame('"r11111111111111111111111111111111"', $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['headers']['If-Match'] ?? null, 'The change goes with the tag the networks\' answer gave.');

        $this->api->answer('DELETE', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 200, ['etag' => '"r22222222222222222222222222222222"'] + A::integrationKey('door', 'Door reader'));
        $this->patch('/admin/keys/'.$keyId, ['name' => 'Door reader', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG, 'drawnBuildingNetwork' => '1', 'drawnRanges' => '198.51.100.0/24', 'ranges' => ''])
            ->assertRedirect('/admin/keys/'.$keyId);
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks'), 'Both left blank on a key that had some clears them.');
        $this->assertSame('"r22222222222222222222222222222222"', $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[1]['headers']['If-Match'] ?? null);

        $this->patch('/admin/keys/'.$keyId, ['name' => 'Door reader', 'heartbeatIntervalSeconds' => '', 'etag' => self::SAMPLE_TAG, 'drawnBuildingNetwork' => '1', 'drawnRanges' => '198.51.100.0/24', 'buildingNetwork' => '1', 'ranges' => "198.51.100.0/24\n"])
            ->assertRedirect('/admin/keys/'.$keyId);
        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks'), 'Networks left as they were call nothing.');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks'));
        $this->assertSame(self::SAMPLE_TAG, $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[2]['headers']['If-Match'] ?? null);
    }

    public function test_the_networks_of_a_key_are_drawn_disabled_for_a_person_who_may_only_view_keys(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));

        $form = $this->get('/admin/keys/'.A::id('door').'/edit')->assertOk();

        $this->assertMatchesRegularExpression('#<fieldset class="mb-3" aria-describedby="keyNetworksHint"\s+disabled data-testid="keyNetworks">#', (string) $form->getContent());
        $form->assertSee('<div class="form-hint" id="keyNetworksHint">', false)->assertSeeInOrder(['id="keyNetworksHint"', NoPermission::WORDS], false);
    }

    public function test_a_key_lists_its_networks_and_a_key_tied_to_hardware_says_whose_it_is_and_is_changed_and_revoked_here(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace']);
        $keyId = A::id('door');
        $tied = ['hardware' => ['id' => A::id('front'), 'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => 'Front door', 'type' => 'reader'], 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + A::integrationKey('door', 'Door reader', ['access.access.check', 'access.toolSession.end']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, $tied);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([$tied, A::integrationKey('script', 'Script', ['system.role.view'])]));

        $page = $this->get('/admin/keys/'.$keyId)->assertOk();
        $list = $this->get('/admin/keys')->assertOk();

        $page->assertSee('data-testid="keyNetworks">Building network, 198.51.100.0/24</dd>', false);
        $page->assertSee('<p data-testid="keyForHardware">Key of <a href="http://localhost/admin/hardware/'.A::id('front').'">Front door</a></p>', false);
        $page->assertSee('data-testid="changeKey"', false)->assertSee('data-testid="replaceKey"', false)->assertSee('data-testid="revokeKey"', false)->assertDontSee('is not changed here');
        $list->assertSee('<div class="form-hint" data-testid="keyForHardware">Key of <a href="http://localhost/admin/hardware/'.A::id('front').'">Front door</a></div>', false);
        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="keyForHardware"'), 'A key tied to nothing says nothing of hardware.');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, ['name' => 'Front door key'] + $tied);
        $this->patch('/admin/keys/'.$keyId, ['name' => 'Front door key', 'heartbeatIntervalSeconds' => '60', 'etag' => self::SAMPLE_TAG, 'drawnBuildingNetwork' => '1', 'drawnRanges' => '198.51.100.0/24', 'buildingNetwork' => '1', 'ranges' => '198.51.100.0/24'])
            ->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'The key was changed.');
        $this->api->answer('DELETE', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader', ['access.access.check', 'access.toolSession.end'], revokedAt: A::MOMENT));
        $this->from('/admin/keys/'.$keyId)->delete('/admin/keys/'.$keyId, ['etag' => self::SAMPLE_TAG])
            ->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'The key was revoked. It no longer works.');
        $this->assertSame(['name' => 'Front door key', 'heartbeatIntervalSeconds' => 60], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['body']);
    }

    /**
     * The part of a page from one text up to the next of another.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
