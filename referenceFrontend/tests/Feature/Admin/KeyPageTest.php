<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * A key's page, which is its form, and the new key's page (docs/design.md API-22, INT-14, SEC-60, ADM-1, D317):
 * the page steps through the list of keys as it was filtered (readIntegrationKeyNeighbors), and its rows lead to
 * it with the list's address; Save sends what the old form sent, the networks first and then the name and how
 * often it calls, each call with the tag the one before it answered, and nothing for a form sent as drawn;
 * networks are set, cleared or left alone from the fields the page draws; the
 * dialog that confirms it is you stands over the page and the form sent again keeps where the page was opened
 * from; a refusal after the networks saved keeps what was typed; a tampered form gives a key no permission, no
 * end and no app; Revoke and Replace send what they sent, once; and a new key is made on a page of its own,
 * whose answer shows the key once, on a whole page kept nowhere, and never again.
 */
final class KeyPageTest extends AdminScreenTestCase
{
    /** A key's value as the API makes one. */
    private const string SECRET = 'mhk_pubdoor_s3cretValueShownOnceAndNeverAgain';

    /** Every permission of keys. */
    private const array MANAGES = ['system.integrationKey.view', 'system.integrationKey.create', 'system.integrationKey.delete', 'system.integrationKey.edit', 'system.integrationKey.replace'];

    /** A newer version tag than the sample's. */
    private const string NEWER = '"r11111111111111111111111111111111"';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));
        $this->api->fallback('GET', '/api/v1/clients', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/permissions', 200, A::list(array_map(static fn (PermissionKey $permission): array => A::personPermission($permission->value), PermissionKey::cases())));
    }

    /**
     * A key's place in the list as the API answers it: second of three.
     *
     * @return array<string, mixed>
     */
    private static function neighbors(): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('newer'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Newer key'],
            'next' => ['id' => A::id('older'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'Older key'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    public function test_the_list_leads_to_each_key_with_its_address_and_the_page_steps_through_it_under_its_filters(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->respond('GET', '/api/v1/integrationKeys', 200, A::list([A::integrationKey('door', 'Door reader')]));
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, A::integrationKey('door', 'Door reader'));
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('door').'/neighbors', 200, self::neighbors());
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/keys?revoked=no&quiet=yes');

        $list = (string) $this->get('/admin/keys?revoked=no&quiet=yes')->assertOk()->getContent();
        $html = (string) $this->get('/admin/keys/'.A::id('door').'?'.$kept)->assertOk()->getContent();

        $this->assertStringContainsString('href="'.url('/admin/keys/'.A::id('door')).'?'.$kept.'">Door reader</a>', $list, 'A row leads to the key\'s page with the list\'s address.');
        $this->assertSame(['quiet' => 'true', 'revoked' => 'false'], $this->api->callsTo('GET', '/api/v1/integrationKeys/'.A::id('door').'/neighbors')[0]['query'], 'The read is asked under the list\'s filters.');
        $head = InPlace::part($html, 'keyHead');
        $this->assertStringContainsString('href="'.url('/admin/keys/'.A::id('newer')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/keys/'.A::id('older')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('action="'.url('/admin/keys/'.A::id('door')).'?'.$kept.'"', $html, 'Save and Revoke keep where the page was opened from.');
        $this->assertStringContainsString('action="'.url('/admin/keys/'.A::id('door').'/replacements').'?'.$kept.'"', $head, 'Replace keeps where the page was opened from.');
        $this->assertStringContainsString('<input type="hidden" name="'.ListUrl::FIELD.'" value="'.e('/admin/keys?revoked=no&quiet=yes').'">', InPlace::part($html, 'keyDetails'), 'The form carries where it was opened from, for the dialog.');
    }

    public function test_replace_of_a_key_its_hardware_is_sent_is_drawn_disabled_pointing_to_the_hardwares_page(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['hardware' => ['id' => A::id('side'), 'etag' => '"r20fcd0d208b55b94bdcadd531e3c3dc7"', 'name' => 'Side door', 'type' => 'legacyReader']] + A::integrationKey('door', 'Side door'));

        $head = InPlace::part((string) $this->get('/admin/keys/'.A::id('door'))->assertOk()->getContent(), 'keyHead');

        InPlace::assertDisabledIn($head, 'replaceKey', "Replace it on its hardware's page, which sends the new key");
    }

    public function test_the_page_draws_its_fields_its_sections_and_its_acts_and_an_untrusted_way_back_is_not_followed(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->respond('GET', '/api/v1/integrationKeys/'.A::id('door'), 200, ['heartbeatIntervalSeconds' => 300, 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + A::integrationKey('door', 'Door reader'));

        $html = (string) $this->get('/admin/keys/'.A::id('door').'?'.ListUrl::FIELD.'='.rawurlencode('https://elsewhere.example/admin/keys'))->assertOk()->getContent();

        $head = InPlace::part($html, 'keyHead');
        $this->assertStringContainsString('href="'.url('/admin/keys').'"', $head, 'Back leads to API keys, not to a place the page does not believe.');
        $this->assertStringNotContainsString('href="https://elsewhere.example', $head);
        $this->assertMatchesRegularExpression('#<a [^>]*href="\#keySection"#', $head);
        $this->assertMatchesRegularExpression('#<a [^>]*href="\#keyPermissionsSection"#', $head);
        $this->assertMatchesRegularExpression('#<a [^>]*href="\#keyUnusualSection"#', $head);
        $this->assertStringContainsString('data-testid="save"', $head);
        $this->assertStringContainsString('Replace the key', $head);
        $this->assertStringContainsString('Revoke the key', $head);
        $this->assertSame(1, substr_count($html, 'data-testid="keyState"'), 'How the key stands is drawn once, in the head.');
        $fields = self::fieldsOf($html);
        $this->assertSame(['Door reader', '300', '1', '198.51.100.0/24'], [$fields['name'] ?? null, $fields['heartbeatIntervalSeconds'] ?? null, $fields['buildingNetwork'] ?? null, $fields['ranges'] ?? null]);
        $this->assertArrayNotHasKey('permissions', $fields, 'What the key may do is no field: it is fixed when it is made.');
    }

    public function test_save_sends_the_networks_then_the_change_each_with_the_tag_the_one_before_answered_and_a_form_sent_as_drawn_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, ['heartbeatIntervalSeconds' => 300] + A::integrationKey('door', 'Door reader'));
        $drawn = self::fieldsOf((string) $this->get('/admin/keys/'.$keyId)->assertOk()->getContent());

        $this->patch('/admin/keys/'.$keyId, $drawn)->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->assertCount(0, $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId));
        $this->assertCount(0, $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks'));

        $this->api->respond('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 200, ['etag' => self::NEWER] + A::integrationKey('door', 'Door reader'));
        $this->api->respond('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));
        $this->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'heartbeatIntervalSeconds' => '', 'ranges' => '203.0.113.7'] + $drawn)
            ->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'Key saved');

        $set = $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks');
        $change = $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId);
        $this->assertCount(1, $set);
        $this->assertCount(1, $change);
        $this->assertSame(['buildingNetwork' => false, 'ranges' => ['203.0.113.7']], $set[0]['body']);
        $this->assertSame(self::SAMPLE_TAG, $set[0]['headers']['If-Match'] ?? null, 'The networks go first, with the tag the page was drawn with.');
        $this->assertSame(['name' => 'Front door', 'heartbeatIntervalSeconds' => null], $change[0]['body'], 'The change sends the name and how often it calls, as the old form did.');
        $this->assertSame(self::NEWER, $change[0]['headers']['If-Match'] ?? null, 'The change goes with the tag the networks\' answer gave.');
    }

    public function test_networks_set_cleared_and_left_as_drawn_each_call_what_they_need_and_the_name_left_as_drawn_calls_nothing(): void
    {
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, ['allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]] + A::integrationKey('door', 'Door reader'));
        $drawn = self::fieldsOf((string) $this->get('/admin/keys/'.$keyId)->assertOk()->getContent());
        $this->assertSame(['1', '1', ''], [$drawn['buildingNetwork'] ?? null, $drawn['drawnBuildingNetwork'] ?? null, $drawn['ranges'] ?? null]);

        $this->api->respond('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 200, ['etag' => self::NEWER, 'allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + A::integrationKey('door', 'Door reader'));
        $this->patch('/admin/keys/'.$keyId, ['ranges' => '198.51.100.0/24'] + $drawn)->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas(AdminFeedback::DONE, 'Key saved');
        $set = $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks');
        $this->assertSame(['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']], $set[0]['body']);
        $this->assertSame($drawn['etag'] ?? null, $set[0]['headers']['If-Match'] ?? null, 'The networks go with the tag the form was drawn with.');

        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId), 'The name and how often it calls, left as drawn, call nothing.');

        $otherId = A::id('gate');
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$otherId, 200, ['allowedNetworks' => ['buildingNetwork' => true, 'ranges' => ['198.51.100.0/24']]] + A::integrationKey('gate', 'Gate reader'));
        $withRange = self::fieldsOf((string) $this->get('/admin/keys/'.$otherId)->assertOk()->getContent());
        $this->assertSame(['1', '198.51.100.0/24'], [$withRange['drawnBuildingNetwork'] ?? null, $withRange['drawnRanges'] ?? null]);
        $this->api->respond('DELETE', '/api/v1/integrationKeys/'.$otherId.'/allowedNetworks', 200, A::integrationKey('gate', 'Gate reader'));
        $cleared = $withRange;
        unset($cleared['buildingNetwork']);
        $this->patch('/admin/keys/'.$otherId, ['ranges' => ''] + $cleared)->assertRedirect('/admin/keys/'.$otherId);
        $clear = $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$otherId.'/allowedNetworks');
        $this->assertCount(1, $clear, 'Both left blank on a key that had some clears them.');
        $this->assertSame($withRange['etag'] ?? null, $clear[0]['headers']['If-Match'] ?? null, 'The clearing goes with the tag the form was drawn with.');

        $this->patch('/admin/keys/'.$otherId, ['ranges' => "198.51.100.0/24\r\n"] + $withRange)->assertRedirect('/admin/keys/'.$otherId)->assertSessionHas(AdminFeedback::DONE, 'Nothing changed');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$otherId.'/allowedNetworks'), 'Networks left as they were call nothing.');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$otherId.'/allowedNetworks'));
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$otherId));
    }

    public function test_a_tampered_form_gives_the_key_no_permission_no_end_and_no_app_and_a_disabled_field_is_not_read(): void
    {
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, ['allowedNetworks' => ['buildingNetwork' => true, 'ranges' => []]] + A::integrationKey('door', 'Door reader'));
        $drawn = self::fieldsOf((string) $this->get('/admin/keys/'.$keyId)->assertOk()->getContent());
        $this->api->respond('PATCH', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Front door'));

        $this->patch('/admin/keys/'.$keyId, ['name' => 'Front door', 'permissions' => ['system.globalAdmin'], 'expiresAt' => '2040-01-01T00:00', 'clientId' => A::id('app'), 'hardwareId' => A::id('front')] + $drawn)->assertRedirect('/admin/keys/'.$keyId);
        $without = $drawn;
        unset($without['ranges'], $without['buildingNetwork']);
        $this->patch('/admin/keys/'.$keyId, $without)->assertRedirect('/admin/keys/'.$keyId);

        $this->assertSame(['name' => 'Front door', 'heartbeatIntervalSeconds' => null], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId)[0]['body'], 'Only the name and how often it calls are sent; the server refuses any other field (malformed).');
        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks'));
        $this->assertSame([], $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks'), 'A box of ranges not sent is never read as any network.');
    }

    public function test_a_change_posted_anyway_by_a_person_who_may_only_view_keys_is_answered_as_its_disabled_fields_and_nothing_is_sent(): void
    {
        $this->signInHolding(['system.integrationKey.view']);
        $keyId = A::id('door');

        $this->patch('/admin/keys/'.$keyId, ['etag' => '"rDrawn"', 'name' => 'Front door', 'drawnName' => 'Door reader', 'ranges' => '192.0.2.0/24', 'drawnRanges' => ''])
            ->assertRedirect('/admin/keys/'.$keyId)->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')), 'Neither the networks nor the name is sent.');
    }

    public function test_the_dialog_stands_over_the_page_and_the_form_sent_again_keeps_where_the_page_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $from = '/admin/keys?revoked=no';
        $page = '/admin/keys/'.$keyId.'?'.ListUrl::FIELD.'='.rawurlencode($from);
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));
        $this->api->fallback('GET', '/api/v1/integrationKeys/'.$keyId.'/neighbors', 200, self::neighbors());
        $drawn = self::fieldsOf((string) $this->get($page)->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 200, ['etag' => self::NEWER] + A::integrationKey('door', 'Door reader'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);

        $this->from(url($page))->patch($page, ['ranges' => '203.0.113.7'] + $drawn)->assertRedirect(url($page));
        $dialog = app(Reauthentications::class)->dialogFor('/admin/keys/'.$keyId);
        $this->assertNotNull($dialog, 'The dialog stands over the key\'s page.');
        $this->assertSame('/admin/keys/'.$keyId, $dialog->sendTo);
        $again = $this->from(url($page))->patch($dialog->sendTo, [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertRedirect(url($page));
        $this->assertSame(['buildingNetwork' => false, 'ranges' => ['203.0.113.7']], $this->api->callsTo('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks')[1]['body']);
        $this->assertSame([], $this->api->callsTo('PATCH', '/api/v1/integrationKeys/'.$keyId), 'The name was left as drawn.');
    }

    public function test_a_change_refused_after_the_networks_saved_comes_back_with_what_was_typed_and_says_the_other_changes_were_saved(): void
    {
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, ['etag' => self::NEWER, 'allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.7']]] + A::integrationKey('door', 'Door reader'));
        $drawn = self::fieldsOf((string) $this->get('/admin/keys/'.$keyId)->assertOk()->getContent());
        $this->api->respond('PUT', '/api/v1/integrationKeys/'.$keyId.'/allowedNetworks', 200, ['etag' => self::NEWER, 'allowedNetworks' => ['buildingNetwork' => false, 'ranges' => ['203.0.113.7']]] + A::integrationKey('door', 'Door reader'));
        $this->api->respond('PATCH', '/api/v1/integrationKeys/'.$keyId, 400, A::refusal('invalidArgument', 'The key could not be changed as sent.', ['name' => 'Give the key a name.']));

        $this->from('/admin/keys/'.$keyId)->patch('/admin/keys/'.$keyId, ['name' => 'A name far too long?', 'ranges' => '203.0.113.7'] + $drawn)->assertRedirect('/admin/keys/'.$keyId);
        $html = (string) $this->get('/admin/keys/'.$keyId)->assertOk()->getContent();

        $details = InPlace::part($html, 'keyDetails');
        $this->assertStringContainsString(SeveralCallSave::OTHERS_SAVED, $details);
        $this->assertStringContainsString('Give the key a name.', $details);
        $this->assertStringContainsString('value="A name far too long?"', $details, 'What was typed is put back.');
        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::NEWER).'">', $details, 'The tag is read afresh, so a second press sends only what still differs.');
    }

    public function test_revoke_sends_its_tag_once_and_keeps_where_the_page_was_opened_from(): void
    {
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/keys?revoked=no');
        $this->api->respond('DELETE', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader', revokedAt: A::MOMENT));
        $this->api->respond('DELETE', '/api/v1/integrationKeys/'.$keyId, 412, A::refusal('changedSinceRead', 'Someone changed this key since you opened it.'));

        $this->delete('/admin/keys/'.$keyId.'?'.$kept, ['etag' => self::SAMPLE_TAG])->assertRedirect(url('/admin/keys/'.$keyId).'?'.$kept)->assertSessionMissing(AdminFeedback::DONE);
        $this->from('/admin/keys/'.$keyId)->delete('/admin/keys/'.$keyId.'?'.$kept, ['etag' => self::SAMPLE_TAG])->assertRedirect(url('/admin/keys/'.$keyId).'?'.$kept);

        $sent = $this->api->callsTo('DELETE', '/api/v1/integrationKeys/'.$keyId);
        $this->assertCount(2, $sent, 'Each press sends one call.');
        $this->assertSame(self::SAMPLE_TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_replace_shows_the_new_value_once_on_a_whole_page_kept_nowhere_and_never_again(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(self::MANAGES);
        $keyId = A::id('door');
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/keys');
        $this->api->respond('POST', '/api/v1/integrationKeys/'.$keyId.'/replace', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverUrl' => 'https://server.example', 'serverCertificateFingerprint' => null, 'send' => null, 'qrCode' => '<svg></svg>', 'etag' => '"rb216b6e93dfc75bf33f2d51ac354836e"']);

        $made = $this->from('/admin/keys/'.$keyId.'?'.$kept)->post('/admin/keys/'.$keyId.'/replacements?'.$kept);

        self::assertAdminPage($made, 201);
        $this->assertSame(1, substr_count((string) $made->getContent(), 'value="'.self::SECRET.'"'), 'The value is drawn once.');
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/integrationKeys/'.$keyId.'/replace'));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/integrationKeys/'.$keyId.'/replace')[0]['headers']['Idempotency-Key'] ?? [], 'No key is sent, so no answer is kept to be replayed.');
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
        $this->get('/admin/keys/'.$keyId.'/replacements')->assertNotFound()->assertDontSee(self::SECRET);
        $this->api->respond('GET', '/api/v1/integrationKeys/'.$keyId, 200, A::integrationKey('door', 'Door reader'));
        $this->get('/admin/keys/'.$keyId)->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_new_key_is_a_page_whose_create_meets_the_dialog_over_it_and_shows_the_key_once_and_never_again(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->signInHolding(self::MANAGES);
        $this->api->respond('POST', '/api/v1/integrationKeys', 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204, null);
        $this->api->respond('POST', '/api/v1/integrationKeys', 201, ['integrationKey' => A::integrationKey('door', 'Door reader'), 'key' => self::SECRET, 'serverUrl' => 'https://server.example', 'serverCertificateFingerprint' => null, 'send' => null, 'qrCode' => '<svg></svg>', 'etag' => '"r65f4000cdc1a7d3975f3b5a1e5bf92bc"']);

        $new = (string) $this->get('/admin/keys/new')->assertOk()->getContent();
        $head = InPlace::part($new, 'keyNewHead');
        $this->assertStringContainsString('href="'.url('/admin/keys').'"', $head, 'Back alone, to API keys.');
        $this->assertStringContainsString('>Create</button>', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringNotContainsString('data-mh-modal-body', $new);
        $this->assertStringNotContainsString('name="'.IdempotencyKeys::FIELD.'"', $new, 'The call that makes a key keeps no answer, so the page sends no idempotency key.');
        $input = ['name' => 'Door reader', 'permissions' => ['system.role.view'], 'expiresAt' => '', 'heartbeatIntervalSeconds' => '300'];
        $this->from(url('/admin/keys/new'))->post('/admin/keys/new', $input)->assertRedirect(url('/admin/keys/new'));
        $dialog = app(Reauthentications::class)->dialogFor('/admin/keys/new');
        $this->assertNotNull($dialog, 'The dialog stands over the new key\'s page.');
        $made = $this->from(url('/admin/keys/new'))->post($dialog->sendTo, [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        self::assertAdminPage($made, 201);
        $this->assertSame(1, substr_count((string) $made->getContent(), 'value="'.self::SECRET.'"'));
        $made->assertDontSee('data-mh-modal-body', false);
        $made->assertSee('It is shown this once and never again. Don&#039;t reload this page: that can make another key.</div>', false);
        $this->assertStringContainsString('no-store', (string) $made->headers->get('Cache-Control'));
        $sent = $this->api->callsTo('POST', '/api/v1/integrationKeys');
        $this->assertCount(2, $sent);
        $this->assertSame(['name' => 'Door reader', 'permissions' => ['system.role.view'], 'heartbeatIntervalSeconds' => 300], $sent[1]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
        $this->get('/admin/keys/new')->assertOk()->assertDontSee(self::SECRET);
        $this->get('/admin/keys')->assertDontSee(self::SECRET);
    }

    public function test_new_key_and_its_create_are_drawn_disabled_with_the_kits_words_for_a_person_who_may_not_make_keys(): void
    {
        $this->signInHolding(['system.integrationKey.view']);

        $new = (string) $this->get('/admin/keys/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]*data-testid="save">Create/', InPlace::part($new, 'keyNewHead'));
        $this->assertMatchesRegularExpression('#<fieldset\s+disabled class="mh-record__fields">#', $new);
        $this->assertStringContainsString('data-testid="keyNoPermission"', $new);
    }

    /**
     * What the page's form sends as it is drawn, as a browser sends it: each field that is not disabled, a box
     * only where it is ticked, and a text area's line breaks as two characters.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="keyForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || in_array($field->getAttribute('name'), ['_method', '_token'], true) || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null
                || $type === 'submit' || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => str_replace("\n", "\r\n", (string) $field->textContent),
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }
}
