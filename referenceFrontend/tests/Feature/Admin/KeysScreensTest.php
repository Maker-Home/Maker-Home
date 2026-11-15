<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Services\Admin\AdminFeedback;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\MemoryLogger;

/**
 * The admin screens for integration keys (docs/design.md API-22, PRM-12, INT-14): the list and its
 * filters, making a key with its value shown once and kept nowhere, changing, revoking and replacing a
 * key, the API's refusals in its words, and the screens not offered to a person who may not view keys.
 */
final class KeysScreensTest extends AdminScreenTestCase
{
    /** A key's value as the API makes one. */
    private const string SECRET = 'mhk_pubkey_s3cretValueShownOnceAndNeverAgain';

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
        self::assertMenuOffers($page, 'Integration keys');
        $page->assertSeeInOrder(['Frontend', 'Working', 'Door reader', 'Gone quiet', 'Old script', 'Revoked']);
        $this->assertSame(['quiet' => 'true', 'revoked' => 'false'], array_intersect_key($this->api->callsTo('GET', '/api/v1/integrationKeys')[0]['query'], ['quiet' => 1, 'revoked' => 1]));
        $page->assertSee('rel="next"', false);
    }

    public function test_a_key_is_shown_as_it_stands_and_the_list_asks_for_the_keys_that_read_personal_data_or_outlived_their_maker(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([
            ['state' => 'ended', 'quiet' => true, 'readsPersonalData' => true] + A::integrationKey('past', 'Past its end', ['members.person.list']),
        ]));

        $page = $this->get('/admin/keys?readsPersonalData=yes&outlivesMaker=no');

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyState">Ended</span>', false)->assertDontSee('data-testid="keyState">Gone quiet', false)->assertDontSee('data-testid="keyState">Working', false);
        $this->assertSame(['readsPersonalData' => 'true', 'outlivesMaker' => 'false'], array_intersect_key($this->api->callsTo('GET', '/api/v1/integrationKeys')[0]['query'], ['readsPersonalData' => 1, 'outlivesMaker' => 1]));
        $page->assertSee('name="readsPersonalData"', false)->assertSee('name="outlivesMaker"', false);
    }

    public function test_a_key_that_has_outlived_its_maker_shows_what_it_holds_now(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['permissionsHeld' => ['system.role.view'], 'outlivesMaker' => true, 'readsPersonalData' => true]
            + A::integrationKey('door', 'Door reader', ['system.role.view', 'members.person.list']));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyState">Holds less than it was given</span>', false)->assertDontSee('data-testid="keyState">Working', false)->assertSee('data-testid="keyOutlivesMaker"', false)->assertSee('data-testid="keyReadsPersonalData"', false);
        $held = (string) preg_replace('/\s+/', ' ', (string) $page->getContent());
        $this->assertMatchesRegularExpression('#data-testid="keyPermissionsHeld"> <ul[^>]*> <li><code>system\.role\.view</code></li> </ul>#', $held, 'It holds now only what its maker still gives.');
    }

    public function test_a_working_key_reads_what_it_holds_now_before_whether_it_has_gone_quiet(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 200, A::list([
            ['permissionsHeld' => [], 'quiet' => true] + A::integrationKey('none', 'Holds none', ['system.role.view']),
            ['permissionsHeld' => ['system.role.view'], 'quiet' => true] + A::integrationKey('less', 'Holds some', ['system.role.view', 'members.person.list']),
            A::integrationKey('all', 'Holds all', ['system.role.view', 'members.person.list']),
        ]));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Holds none', 'Holds nothing now', 'Holds some', 'Holds less than it was given', 'Holds all', 'Working']);
        $page->assertDontSee('Works')->assertDontSee('data-testid="keyState">Gone quiet', false);
    }

    public function test_a_key_past_its_end_is_offered_no_replacement_and_no_change_and_says_a_new_key_is_made_instead(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('past'), 200, ['state' => 'ended', 'endsAt' => A::MOMENT, 'permissionsHeld' => []] + A::integrationKey('past', 'Past its end'));

        $page = $this->get('/admin/keys/'.A::id('past'));

        self::assertAdminPage($page);
        $page->assertSee('data-testid="keyState">Ended</span>', false)->assertSee('data-testid="keyEndedHint"', false)->assertSee('make a new key in its place');
        $page->assertDontSee('Replace the key')->assertDontSee('id="replaceKey"', false)->assertDontSee('data-testid="changeKeyForm"', false);
        $page->assertSee('Revoke the key');
    }

    public function test_a_revoked_key_is_offered_nothing_to_do(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('old'), 200, A::integrationKey('old', 'Old script', revokedAt: A::MOMENT));

        $page = $this->get('/admin/keys/'.A::id('old'));

        self::assertAdminPage($page);
        $page->assertDontSee('Replace the key')->assertDontSee('Revoke the key')->assertDontSee('data-testid="changeKeyForm"', false);
    }

    public function test_this_sites_own_key_says_in_the_page_and_both_dialogs_that_replacing_or_revoking_it_stops_the_site(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('front'), 200, ['publicId' => 'testFront'] + A::integrationKey('front', 'Frontend'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));

        $own = $this->get('/admin/keys/'.A::id('front'));
        $other = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($own);
        $own->assertSee('data-testid="ownKey"', false)->assertSee('data-testid="ownKeyRevokeWarning"', false)->assertSee('data-testid="ownKeyReplaceWarning"', false);
        $own->assertSee('mh client add-key</code> on the server for this site\'s client', false)->assertDontSee('mh client add --frontend-key')->assertSee('MH_FRONTEND_KEY');
        $other->assertOk()->assertDontSee('data-testid="ownKey', false);
    }

    public function test_a_key_lists_its_unusual_uses_as_the_api_answers_them(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['unusualUses' => [
            ['kind' => 'newAddress', 'address' => '203.0.113.7', 'day' => null, 'at' => '2030-01-14T22:00:00Z'],
            ['kind' => 'unusualVolume', 'address' => null, 'day' => '2030-01-12', 'at' => '2030-01-13T00:05:00Z'],
        ]] + A::integrationKey('door', 'Door reader'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('calm'), 200, A::integrationKey('calm', 'Calm key'));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Unusual uses', 'Called from a new address', '203.0.113.7', '14 Jan 2030, 22:00 UTC', 'Far more calls than on its usual days', '2030-01-12, a UTC day', '13 Jan 2030, 00:05 UTC']);
        $this->get('/admin/keys/'.A::id('calm'))->assertSee('No unusual use of this key was counted lately.');
    }

    public function test_a_person_who_may_not_view_keys_is_not_offered_them_and_is_shown_the_refusal(): void
    {
        $this->signInHolding(['system.role.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys', 403, A::refusal('permissionMissing', 'You may not see the keys.', permission: 'system.integrationKey.view'));

        $page = $this->get('/admin/keys');

        self::assertAdminPage($page, 403);
        self::assertMenuLacks($page, 'Integration keys');
        $page->assertSeeInOrder(['You may not see the keys.', 'The permission missing is <code>system.integrationKey.view</code>. A system admin can give you a role that holds it.'], false);
        $page->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_a_form_refused_for_a_missing_permission_names_the_permission_under_the_apis_words(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $keyId = A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 403, A::refusal('permissionMissing', 'You may not change keys.', permission: 'system.integrationKey.manage'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));

        $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'expectedEverySeconds' => ''])->assertRedirect('/admin/keys/'.$keyId);

        $page = $this->get('/admin/keys/'.$keyId);
        self::assertAdminPage($page);
        $page->assertSeeInOrder(['data-testid="refusal"', 'You may not change keys.', 'data-testid="refusalPermission"', '<code>system.integrationKey.manage</code>'], false);
    }

    public function test_a_refusal_that_is_not_for_a_missing_permission_names_no_permission(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('other'), 404, A::refusal('notFound', 'There is no such key.'));

        $this->get('/admin/keys/'.A::id('other'))->assertSee('There is no such key.')->assertDontSee('data-testid="refusalPermission"', false);
    }

    public function test_the_new_key_form_offers_every_permission_but_those_for_a_person_only(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/keys/new');

        self::assertAdminPage($page);
        $page->assertSee('value="system.role.view"', false)->assertSee('value="members.person.list"', false);
        $page->assertDontSee('value="members.signIn.own"', false);
        $page->assertSee('min="60" max="31536000"', false)->assertSee('maxlength="100"', false)->assertDontSee('min="1"', false);
    }

    public function test_making_a_key_asks_for_a_proof_and_shows_its_value_once_and_keeps_it_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $input = ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'endsAt' => '', 'expectedEverySeconds' => '300'];

        $answer = $this->sendThroughFreshProof('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET], '/admin/keys/new', 'POST', '/admin/keys', $input, 'makeIntegrationKey', []);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('value="'.self::SECRET.'"', false)->assertSee('shown this once');
        $this->assertSame(['name' => 'Door reader', 'permissions' => ['system.role.view'], 'expectedEverySeconds' => 300], $this->api->callsTo('POST', '/api/v1/integrationKeys')[1]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));
        $this->get('/admin/keys/'.A::id('door'))->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_a_key_the_api_refuses_comes_back_to_its_form_with_the_field_marked(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $this->api->answer('POST', '/api/v1/integrationKeys', 422, A::refusal('endDateNeeded', 'A key that reads personal data carries an end date.', ['endsAt' => 'Give the key an end.']));
        $this->api->answer('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $answer = $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Export', 'permissions' => ['members.person.list'], 'endsAt' => '', 'expectedEverySeconds' => '']);

        $this->assertBackWithRefusal($answer, '/admin/keys/new', 'A key that reads personal data carries an end date.', 'keyEndsAt');
        $this->assertSame(['name' => 'Export', 'permissions' => ['members.person.list']], $this->api->callsTo('POST', '/api/v1/integrationKeys')[0]['body']);
    }

    public function test_a_number_of_seconds_that_is_not_one_is_marked_before_the_api_is_asked(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);

        $this->from('/admin/keys/new')->post('/admin/keys', ['name' => 'Door', 'permissions' => [], 'expectedEverySeconds' => 'often'])
            ->assertRedirect('/admin/keys/new')->assertSessionHas(AdminFeedback::REFUSAL);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/integrationKeys'));
    }

    public function test_a_key_shows_what_it_holds_and_its_value_never(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $this->api->answer('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader', ['system.role.view', 'members.person.list']));

        $page = $this->get('/admin/keys/'.A::id('door'));

        self::assertAdminPage($page);
        $page->assertSee('pubdoor')->assertSee('system.role.view')->assertSee('members.person.list');
        $page->assertSee('Revoke the key')->assertSee('Replace the key');
        $page->assertSee('href="http://localhost/admin/people/'.A::id('maker').'">Sample Maker</a>', false);
        $page->assertSee('A key that needs another end is a new key');
        $page->assertSee('min="60" max="31536000"', false)->assertSee('maxlength="100"', false);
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
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('door');
        $this->api->answer('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));

        $this->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'expectedEverySeconds' => ''])
            ->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'The key was changed.');
        $this->assertSame(['name' => 'Front door', 'expectedEverySeconds' => null], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['body']);
    }

    public function test_revoking_a_key_asks_for_a_proof_when_the_api_wants_one(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('door');

        $answer = $this->sendThroughFreshProof('DELETE', '/api/v1/integrationKeys/'.$keyId, 204, null, '/admin/keys/'.$keyId, 'DELETE', '/admin/keys/'.$keyId, [], 'revokeIntegrationKey', ['integrationKeyId' => $keyId]);

        $answer->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'The key was revoked. It no longer works.');
    }

    public function test_replacing_a_key_shows_the_new_value_once(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('door');

        $answer = $this->sendThroughFreshProof('POST', '/api/v1/integrationKeys/'.$keyId.'/replacements', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET], '/admin/keys/'.$keyId, 'POST', '/admin/keys/'.$keyId.'/replacements', [], 'replaceIntegrationKey', ['integrationKeyId' => $keyId]);

        self::assertAdminPage($answer, 201);
        $answer->assertSee('The key was replaced')->assertSee('value="'.self::SECRET.'"', false);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
    }

    public function test_a_replacement_the_api_refuses_is_shown_in_its_words(): void
    {
        $this->signInHolding(['system.integrationKey.view', 'system.integrationKey.manage']);
        $keyId = A::id('door');
        $this->api->answer('POST', '/api/v1/integrationKeys/'.$keyId.'/replacements', 422, A::refusal('permissionNotHeld', 'You do not hold every permission this key holds.'));
        $this->api->answer('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));

        $this->assertBackWithRefusal($this->from('/admin/keys/'.$keyId)->post('/admin/keys/'.$keyId.'/replacements'), '/admin/keys/'.$keyId, 'You do not hold every permission this key holds.');
    }
}
