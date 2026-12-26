<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\DirectorySyncs\ListDirectorySyncs;
use App\Http\Controllers\Admin\DirectorySyncs\RemoveDirectorySync;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\IdempotencyKeys;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Directory sync page, with the client faked: each directory sync with its channel and status, Add a directory sync
 * as a page that is its form sending its key again after the reauthentication, Stop syncing confirmed and the list
 * redrawn in place, and Add, Sync and Stop syncing drawn disabled for a person who may view and not manage directory
 * syncs (SLK-4).
 */
final class DirectorySyncsScreensTest extends AdminScreenTestCase
{
    /** The version tag a form sends back, as the record's read answers it. */
    private const string TAG = '"r0000000000000000000000000000a5a5"';

    /** A key a form sent. */
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** Where the directory syncs are. */
    private const string CHANNELS = '/api/v1/directorySyncs';

    /** Where the chat plugins' channels are read. */
    private const string CHAT = '/api/v1/chatChannels';

    /** Where the chat services that sync channels are read. */
    private const string SERVICES = '/api/v1/directorySyncTransports';

    /** A directory sync's set: the holders of the front desk role. */
    private const array FRONT = ['set' => 'roleHolders', 'record' => ['id' => 'frontxxx', 'etag' => '"r1bbe16f29809534cfd4d8611e062fec8"', 'name' => 'Front desk']];

    /** What a person who manages channels holds. */
    private const array MANAGES = ['messages.directorySync.view', 'messages.chatChannel.view', 'messages.directorySync.create', 'messages.directorySync.delete', 'messages.peopleSet.view'];

    public function test_the_list_shows_each_syncs_directory_channel_removal_sync_and_status_and_reads_the_syncs_the_sets_and_the_services(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->respond('GET', self::CHANNELS, 200, A::list([
            self::channel('members', 'members', ['set' => 'goodStandingOrGrace', 'record' => null], private: true, syncedAt: A::MOMENT),
            self::channel('plan', 'monthly', ['set' => 'onPlan', 'record' => ['id' => A::id('monthly'), 'etag' => '"r1bbe16f29809534cfd4d8611e062fec6"', 'name' => 'Monthly plan']], removesPeople: false, problem: 'Chat could not be reached, or did not answer as expected. Nothing was changed, and the next sync tries again.'),
            self::channel('gone', 'old-role', ['set' => 'roleHolders', 'record' => null]),
            self::channel('other', 'helpers', ['set' => 'instructors', 'record' => null]),
            self::channel('later', 'laser-class', ['set' => 'programRegistrants', 'record' => ['id' => A::id('laser'), 'etag' => '"r1bbe16f29809534cfd4d8611e062fec7"', 'name' => 'Laser cutting']]),
        ], 'nextPage'));
        $this->api->respond('GET', '/api/v1/peopleSets', 200, A::list([...self::sets(), ['etag' => '"rbd51165ec69a254bf533cd0894180053"', 'set' => 'programRegistrants', 'recordType' => 'program', 'words' => 'the people registered for one program']]));
        $this->api->respond('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));

        $page = $this->get('/admin/directory-syncs');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Directory sync');
        $page->assertSeeInOrder(['Directory sync', 'Keeps chat channels in sync with the directory, or a part of it.', 'Add a directory sync', 'Directory syncs']);
        $page->assertSeeInOrder(['Directory', 'Channel', 'Removes people', 'Last synced', 'Status', 'Actions']);
        $page->assertSeeInOrder(['Member directory', 'Chat: <a href="http://localhost/admin/directory-syncs/'.A::id('members').'?from=%2Fadmin%2Fdirectory-syncs" data-testid="directorySyncLink">members</a>', 'Private', 'Yes', '<time datetime="2030-01-15T09:30:00Z">', 'OK', 'Stop syncing'], false);
        $page->assertSeeInOrder(['Plan directory: Monthly plan', 'monthly</a>', 'No', 'Not yet', 'Chat could not be reached, or did not answer as expected. Nothing was changed, and the next sync tries again.']);
        $page->assertSee('Role directory: No longer on record')->assertSee('Instructor directory')->assertSee('The people registered for one program: Laser cutting');
        $page->assertSee('href="http://localhost/admin/directory-syncs/new" data-testid="addDirectorySync"', false)->assertSee('cursor=nextPage', false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="channelPrivate"'));
        InPlace::part((string) $page->getContent(), ListDirectorySyncs::PART);
        $called = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->callsBesideTheOrganization());
        $this->assertSame(['GET '.self::CHANNELS, 'GET /api/v1/peopleSets', 'GET '.self::SERVICES], array_values(array_filter($called, static fn (string $call): bool => ! str_starts_with($call, 'GET /api/v1/tokens') && ! str_starts_with($call, 'GET /api/v1/people/'))));
    }

    public function test_an_empty_list_says_so_and_a_refused_one_is_drawn_in_its_place(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHANNELS, 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('GET', self::CHANNELS, 503, A::refusal('unavailable', 'The member system is busy. Try again in a moment.'));

        $this->get('/admin/directory-syncs')->assertOk()->assertSee('No directory syncs yet.');
        $refused = (string) $this->get('/admin/directory-syncs')->assertOk()->getContent();

        $this->assertStringContainsString('The member system is busy. Try again in a moment.', InPlace::part($refused, ListDirectorySyncs::PART));
        $this->assertStringContainsString('Add a directory sync', $refused);
    }

    public function test_add_is_drawn_disabled_where_no_chat_plugin_syncs_channels_and_its_form_says_so(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([]));
        $this->api->respond('GET', self::CHANNELS, 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));

        $page = $this->get('/admin/directory-syncs');
        $form = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-outline-secondary" disabled title="You can&\#039;t add a directory sync until a chat plugin that syncs channels is enabled." data-testid="addDirectorySync">#', (string) $page->getContent());
        $page->assertSee("You can't add a directory sync until a chat plugin that syncs channels is enabled.");
        $this->assertStringContainsString('You can&#039;t add a directory sync until a chat plugin that syncs channels is enabled.', $form);
        $this->assertStringNotContainsString('data-testid="directorySyncForm"', $form);
        $this->assertSame([], $this->api->callsTo('GET', self::CHAT));
    }

    public function test_the_form_with_one_service_offers_its_channels_not_synced_yet_a_new_one_and_the_parts_and_carries_a_key(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk'), self::chat('members', 'members', A::id('members'))], 'more'), 'unreachable' => []]);
        $this->api->respond('GET', self::CHAT, 200, [...A::list([self::chat('quiet', 'quiet', private: true)]), 'unreachable' => []]);
        $this->scriptChoices();

        $form = $this->get('/admin/directory-syncs/new');

        self::assertAdminPage($form);
        $head = InPlace::part((string) $form->getContent(), 'directorySyncNewHead');
        $this->assertStringContainsString('href="http://localhost/admin/directory-syncs" title="Back to Directory sync" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head);
        $this->assertMatchesRegularExpression('#<form id="directorySyncNewForm"[^>]*action="http://localhost/admin/directory-syncs/new"[^>]*data-mh-page#', (string) $form->getContent(), 'It is sent to its own address, as a page.');
        $this->assertStringNotContainsString('data-mh-modal-body', (string) $form->getContent());
        $form->assertSeeInOrder(['Add a directory sync', 'Directory', 'Member directory', 'Plan directory', 'Role directory', 'Plan', 'Monthly plan', 'Role', 'Front desk', 'Chat service: Chat', 'Channel', 'An existing channel', 'A new channel', 'Existing channel', 'talk', 'quiet, private', 'Name', 'Private']);
        $form->assertSee('People are added within ten minutes. People who leave this part of the directory are removed from the channel and told.');
        $this->assertMatchesRegularExpression('#form="directorySyncNewForm"[^>]*>\s*Sync\s*<#', $head);
        $form->assertSee('name="channelId['.A::id('chatPlugin').']"', false)->assertSee('value="general-talk"', false)->assertDontSee('value="members"', false);
        $form->assertSee('<input type="hidden" name="pluginId" value="'.A::id('chatPlugin').'">', false)->assertSee('name="channelName"', false)->assertDontSee('newChannelDisabled');
        $chat = $this->api->callsTo('GET', self::CHAT);
        $this->assertCount(2, $chat);
        $this->assertSame('200', $chat[0]['query']['limit']);
        $this->assertSame('more', $chat[1]['query']['cursor']);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/peopleSets'));
        $form->assertDontSee('channelsMore');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="'.IdempotencyKeys::FIELD.'" value="[0-9a-f]{32}">#', (string) $form->getContent());
    }

    public function test_the_form_for_a_person_who_may_not_see_the_parts_of_the_directory_says_so_in_their_place(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->fallback('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'unreachable' => []]);
        $this->api->fallback('GET', '/api/v1/peopleSets', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'messages.peopleSet.view'));

        $html = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#data-testid="directorySyncParts">.*?</fieldset>#s', $html, $found));
        $parts = $found[0] ?? '';

        $this->assertStringContainsString('You do not have permission to see the parts of the directory, so you can&#039;t choose one.', $parts);
        $this->assertStringContainsString('messages.peopleSet.view', $parts);
    }

    public function test_the_form_says_how_many_channels_it_shows_where_the_chat_services_hold_more_than_one_request_reads(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'totalSize' => 2000, 'totalSizeIsMore' => true, 'unreachable' => []]);
        $this->scriptChoices();

        $form = $this->get('/admin/directory-syncs/new')->assertOk();

        $form->assertSee('<div class="form-text" data-testid="channelsMore">Showing the first 2,000 channels.</div>', false);
        $this->assertSame('true', $this->api->callsTo('GET', self::CHAT)[0]['query']['returnTotalSize']);
    }

    public function test_the_form_names_each_chat_plugin_that_could_not_be_reached_and_lists_the_channels_of_the_others(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'unreachable' => [['id' => A::id('otherChat'), 'etag' => '"r5435d98aa161912cf3e9823677396232"', 'name' => 'Other chat']]]);
        $this->scriptChoices();

        $form = $this->get('/admin/directory-syncs/new')->assertOk();

        $form->assertSee('<div class="form-text" data-testid="channelsUnreachable">The Other chat plugin could not be reached just now, so its channels are not listed.</div>', false);
        $form->assertSee('general-talk', false);
    }

    public function test_the_form_with_two_services_offers_a_radio_for_each_and_a_select_of_each_ones_channels_shown_with_it(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat'), self::service('otherChat', 'Other chat')]));
        $this->api->respond('GET', self::CHAT, 200, [...A::list([self::chat('one', 'one'), self::chat('two', 'two', plugin: 'otherChat')]), 'unreachable' => []]);
        $this->scriptChoices();

        $form = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<legend class="form-label required">Chat service</legend>.*name="pluginId" value="'.A::id('chatPlugin').'"\s*required checked.*Chat</span>.*name="pluginId" value="'.A::id('otherChat').'".*Other chat</span>#s', $form);
        $this->assertMatchesRegularExpression('#data-mh-shown-when="pluginId:'.A::id('chatPlugin').'".*name="channelId\['.A::id('chatPlugin').'\]".*value="one".*data-mh-shown-when="pluginId:'.A::id('otherChat').'".*name="channelId\['.A::id('otherChat').'\]".*value="two"#s', $form);
        $this->assertStringNotContainsString('<input type="hidden" name="pluginId"', $form);
        $this->assertMatchesRegularExpression('#value="new"(?![^>]*checked)[^>]*>#', $form);
    }

    public function test_an_existing_channel_is_synced_from_its_page_with_its_key_and_goes_to_the_list(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url('/admin/directory-syncs');
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('POST', self::CHANNELS, 201, self::channel('made', 'talk', ['set' => 'onPlan', 'record' => ['id' => A::id('monthly'), 'etag' => '"r1bbe16f29809534cfd4d8611e062fec6"', 'name' => 'Monthly plan']]));
        $this->api->respond('GET', self::CHANNELS, 200, A::list([self::channel('made', 'talk', ['set' => 'onPlan', 'record' => ['id' => A::id('monthly'), 'etag' => '"r1bbe16f29809534cfd4d8611e062fec6"', 'name' => 'Monthly plan']])]));

        $this->from(url('/admin/directory-syncs/new'))->post('/admin/directory-syncs/new', ['channel' => 'existing', 'pluginId' => A::id('chatPlugin'), 'channelId' => [A::id('chatPlugin') => 'C0TALK', A::id('otherChat') => 'C0ELSE'], 'set' => 'onPlan', 'planId' => A::id('monthly'), 'roleId' => A::id('front'), IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect($page);
        $html = (string) $this->get($page)->assertOk()->getContent();

        $sent = $this->api->callsTo('POST', self::CHANNELS);
        $this->assertSame(['pluginId' => A::id('chatPlugin'), 'peopleSet' => ['set' => 'onPlan', 'recordId' => A::id('monthly')], 'channelId' => 'C0TALK'], $sent[0]['body']);
        $this->assertSame(self::KEY, $sent[0]['headers']['Idempotency-Key']);
        $this->assertStringContainsString('Plan directory: Monthly plan', InPlace::part($html, ListDirectorySyncs::PART));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_a_new_channel_is_made_by_its_name_private_at_the_chosen_service(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->respond('POST', self::CHANNELS, 201, self::channel('made', 'laser-people', ['set' => 'goodStandingOrGrace', 'record' => null], private: true));

        $this->post('/admin/directory-syncs/new', ['channel' => 'new', 'pluginId' => A::id('chatPlugin'), 'channelName' => 'laser-people', 'channelPrivate' => '1', 'channelId' => [A::id('chatPlugin') => ''], 'set' => 'goodStandingOrGrace', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect('/admin/directory-syncs');

        $sent = $this->api->callsTo('POST', self::CHANNELS)[0];
        $this->assertSame(['pluginId' => A::id('chatPlugin'), 'peopleSet' => ['set' => 'goodStandingOrGrace'], 'channelName' => 'laser-people', 'channelPrivate' => true], $sent['body']);
        $this->assertSame(self::KEY, $sent['headers']['Idempotency-Key']);
        $this->assertNull(session(AdminFeedback::DONE));
    }

    public function test_an_add_that_asks_a_reauthentication_draws_the_dialog_over_its_page_and_is_sent_again_with_its_key_or_cancelled_with_it_kept(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->fallback('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'unreachable' => []]);
        $this->scriptChoices();
        $this->api->respond('POST', self::CHANNELS, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 201, A::begunReauthentication());
        $this->api->respond('POST', '/api/v1/frontendReauthentications/'.A::id('reauthentication').'/answers', 204);
        $this->api->respond('POST', self::CHANNELS, 201, self::channel('made', 'talk', ['set' => 'goodStandingOrGrace', 'record' => null]));
        $this->api->respond('POST', self::CHANNELS, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 201, A::begunReauthentication());
        $fields = ['channel' => 'existing', 'pluginId' => A::id('chatPlugin'), 'channelId' => [A::id('chatPlugin') => 'C0TALK'], 'set' => 'goodStandingOrGrace', IdempotencyKeys::FIELD => self::KEY];
        $new = url('/admin/directory-syncs/new');

        $this->from($new)->post('/admin/directory-syncs/new', $fields)->assertRedirect($new);

        $this->assertSame(['operationId' => 'createDirectorySync', 'pathParameters' => []], $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body']);
        $dialog = app(Reauthentications::class)->dialogFor('/admin/directory-syncs/new');
        $this->assertNotNull($dialog, 'The one dialog is kept for the page the form was sent from.');
        $this->from($new)->post('/admin/directory-syncs/new', [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('/admin/directory-syncs');
        $sent = $this->api->callsTo('POST', self::CHANNELS);
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0]['body'], $sent[1]['body'], 'The answer of the dialog sends the form the page held.');
        $this->assertSame([self::KEY, self::KEY], [$sent[0]['headers']['Idempotency-Key'], $sent[1]['headers']['Idempotency-Key']]);

        $this->from($new)->post('/admin/directory-syncs/new', $fields)->assertRedirect($new);
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');
        $this->get('/confirm/cancel?state='.urlencode($state))->assertRedirect($new);
        $html = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();
        $this->assertStringContainsString('name="idempotencyKey" value="'.self::KEY.'"', $html, 'Cancelled, the page keeps its key, so a second Sync makes one.');
        $this->assertCount(3, $this->api->callsTo('POST', self::CHANNELS));
    }

    public function test_each_refusal_of_an_add_is_drawn_on_its_page_in_the_servers_words_and_an_unsure_one_keeps_its_key(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->fallback('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'unreachable' => []]);
        $this->scriptChoices();
        $refusals = [
            [409, 'channelAlreadySynced', 'You can\'t sync a channel twice. Change the directory it follows on its page instead.'],
            [422, 'unknownReference', 'That plan is not on record.'],
            [422, 'chatTransportOff', 'You can\'t sync a Chat channel while the Chat plugin is disabled.'],
            [422, 'channelNotSyncable', 'You can\'t sync that channel: Chat does not list it. Choose one of the channels it lists.'],
            [503, 'unavailable', 'The Chat plugin cannot be reached now. Try again shortly.'],
        ];
        $fields = ['channel' => 'existing', 'pluginId' => A::id('chatPlugin'), 'channelId' => [A::id('chatPlugin') => 'C0TALK'], 'set' => 'goodStandingOrGrace', IdempotencyKeys::FIELD => self::KEY];
        foreach ($refusals as [$status, $code, $words]) {
            $this->api->respond('POST', self::CHANNELS, $status, A::refusal($code, $words));
        }
        $body = '';
        foreach ($refusals as [, $code, $words]) {
            $this->from(url('/admin/directory-syncs/new'))->post('/admin/directory-syncs/new', $fields)->assertRedirect('/admin/directory-syncs/new');
            $body = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();

            $this->assertMatchesRegularExpression('#data-testid="directorySyncRefused".*'.preg_quote(e($words), '#').'#s', $body, $code);
        }
        $this->assertStringContainsString('value="'.self::KEY.'"', $body);
    }

    public function test_a_refusal_naming_the_channels_name_is_drawn_under_name(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->fallback('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'unreachable' => []]);
        $this->scriptChoices();
        $words = 'A channel in Chat already has that name. Choose that channel, or another name.';
        $this->api->respond('POST', self::CHANNELS, 409, A::refusal('channelNameTaken', $words, ['channelName' => $words]));

        $this->from(url('/admin/directory-syncs/new'))->post('/admin/directory-syncs/new', ['channel' => 'new', 'pluginId' => A::id('chatPlugin'), 'channelName' => 'talk', 'set' => 'goodStandingOrGrace', IdempotencyKeys::FIELD => self::KEY])
            ->assertRedirect('/admin/directory-syncs/new');
        $body = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#name="channelName".*?'.preg_quote(e($words), '#').'#s', $body);
        $this->assertMatchesRegularExpression('#value="new"\s*required checked#', $body);
    }

    public function test_a_refused_read_of_the_chat_channels_is_drawn_on_the_page_with_no_form_and_no_sync(): void
    {
        $this->signInHolding(self::MANAGES);
        $this->api->respond('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHAT, 503, A::refusal('unavailable', 'The chat service did not answer. Try again in a moment.'));

        $page = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="save"', InPlace::part($page, 'directorySyncNewHead'));
        $this->assertStringContainsString('The chat service did not answer. Try again in a moment.', $page);
        $this->assertStringNotContainsString('data-testid="directorySyncForm"', $page);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/peopleSets'));
    }

    public function test_each_rows_stop_goes_with_its_own_tag_and_after_a_change_since_only_the_refused_row_keeps_the_tag_it_sent(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url('/admin/directory-syncs');
        $drawn = '"r00000000000000000000000000000001"';
        $helpers = '"r00000000000000000000000000000002"';
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHANNELS, 200, A::list([
            ['etag' => $drawn] + self::channel('members', 'members', ['set' => 'goodStandingOrGrace', 'record' => null]),
            ['etag' => $helpers] + self::channel('helpers', 'helpers', ['set' => 'goodStandingOrGrace', 'record' => null]),
        ]));
        $this->api->respond('DELETE', self::CHANNELS.'/'.A::id('members'), 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->respond('GET', self::CHANNELS, 200, A::list([
            ['etag' => '"r0000000000000000000000000000beef"'] + self::channel('members', 'members', ['set' => 'goodStandingOrGrace', 'record' => null]),
            ['etag' => $helpers] + self::channel('helpers', 'helpers', ['set' => 'goodStandingOrGrace', 'record' => null]),
        ]));
        $rowTag = static fn (string $html, string $word): string => preg_match('#action="[^"]*/admin/directory-syncs/'.A::id($word).'".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get($page)->assertOk()->getContent();
        $this->call('DELETE', '/admin/directory-syncs/'.A::id('members'), ['etag' => $drawn, RemoveDirectorySync::DIRECTORY_SYNC => A::id('members')], [], [], InPlace::pressed(ListDirectorySyncs::PART, $page))->assertRedirect($page);
        $list = InPlace::part((string) $this->get($page, InPlace::read(ListDirectorySyncs::PART))->assertOk()->getContent(), ListDirectorySyncs::PART);

        $this->assertSame([$drawn, $helpers], [$rowTag($first, 'members'), $rowTag($first, 'helpers')]);
        $this->assertSame($drawn, $this->api->callsTo('DELETE', self::CHANNELS.'/'.A::id('members'))[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('Someone changed this since you opened it. Open it again and make your change there.', $list);
        $this->assertSame([$drawn, $helpers], [$rowTag($list, 'members'), $rowTag($list, 'helpers')], 'The refused row keeps the tag it sent; the others carry their own.');
    }

    public function test_stop_syncing_is_confirmed_and_redraws_the_list_in_place_or_goes_back_to_it(): void
    {
        $this->signInHolding(self::MANAGES);
        $page = url('/admin/directory-syncs');
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
        $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        $this->api->respond('GET', self::CHANNELS, 200, A::list([self::channel('members', 'members', ['set' => 'goodStandingOrGrace', 'record' => null])]));
        $this->api->respond('DELETE', self::CHANNELS.'/'.A::id('members'), 204);
        $this->api->respond('GET', self::CHANNELS, 200, A::list([]));
        $this->api->respond('DELETE', self::CHANNELS.'/'.A::id('helpers'), 204);

        $list = InPlace::part((string) $this->get($page)->assertOk()->getContent(), ListDirectorySyncs::PART);
        $this->call('DELETE', '/admin/directory-syncs/'.A::id('members'), ['etag' => self::TAG, RemoveDirectorySync::CHANNEL_NAME => 'members'], [], [], InPlace::pressed(ListDirectorySyncs::PART, $page))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get($page, InPlace::read(ListDirectorySyncs::PART))->getContent();
        $plain = $this->from($page)->delete('/admin/directory-syncs/'.A::id('helpers'), ['etag' => self::TAG, RemoveDirectorySync::CHANNEL_NAME => 'helpers']);

        $this->assertStringContainsString('Stop syncing members?', $list);
        $this->assertStringContainsString('The Chat channel and everyone in it stay. Nobody is added or removed any more.', $list);
        $this->assertStringContainsString('<input type="hidden" name="channelName" value="members">', $list);
        $this->assertStringContainsString('data-mh-target="directorySyncsList"', $list);
        $this->assertStringContainsString('No directory syncs yet.', InPlace::part($html, ListDirectorySyncs::PART));
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $plain->assertRedirect($page);
        $this->assertNull(session(AdminFeedback::DONE));
        $this->assertCount(1, $this->api->callsTo('DELETE', self::CHANNELS.'/'.A::id('helpers')));
    }

    public function test_a_person_who_may_view_and_not_manage_directory_syncs_is_shown_add_and_stop_syncing_disabled(): void
    {
        $script = function (): void {
            $this->api->respond('GET', self::CHANNELS, 200, A::list([self::channel('members', 'members', ['set' => 'goodStandingOrGrace', 'record' => null])]));
            $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list(self::sets()));
            $this->api->fallback('GET', self::SERVICES, 200, A::list([self::service('chatPlugin', 'Chat')]));
        };
        $this->signInHolding(['messages.directorySync.view']);
        $script();

        $page = $this->get('/admin/directory-syncs');

        self::assertControlDisabled($page, 'addDirectorySync');
        self::assertControlDisabled($page, 'stopDirectorySync');
        $this->assertControlsDisabledNotLeftOut('/admin/directory-syncs', [PermissionKey::MessagesDirectorySyncView], $script);
        $this->signInHolding(['messages.directorySync.view', 'messages.chatChannel.view', 'messages.peopleSet.view']);
        $script();
        $this->api->fallback('GET', self::CHAT, 200, [...A::list([self::chat('general-talk', 'talk')]), 'unreachable' => []]);
        $this->scriptChoices();
        $new = (string) $this->get('/admin/directory-syncs/new')->assertOk()->getContent();
        InPlace::assertDisabledIn(InPlace::part($new, 'directorySyncNewHead'), 'save');
        $this->assertStringContainsString('<fieldset disabled class="mh-record__fields">', $new, 'Its fields are drawn disabled.');
    }

    public function test_a_directory_sync_s_page_draws_its_directory_filled_in_its_facts_and_stop_syncing_in_more(): void
    {
        $this->signInHolding([...self::MANAGES, 'messages.directorySync.edit']);
        $this->scriptChoices();
        $this->api->respond('GET', self::CHANNELS.'/'.A::id('team'), 200, self::channel('team', 'front-team', self::FRONT, private: true, syncedAt: A::MOMENT));

        $page = $this->get('/admin/directory-syncs/'.A::id('team'))->assertOk();
        $html = (string) $page->getContent();

        self::assertAdminPage($page);
        $this->assertStringContainsString('action="http://localhost/admin/directory-syncs/'.A::id('team').'" data-mh-page data-testid="directorySyncChangeForm"', $html);
        $this->assertMatchesRegularExpression('#name="set" value="roleHolders"[^>]*checked#', $html, 'The directory it follows is chosen.');
        $this->assertMatchesRegularExpression('#<option value="'.A::id('front').'" selected>Front desk</option>#', $html, 'Its role is chosen.');
        $page->assertSeeInOrder(['Chat service', 'Chat', 'Channel', 'front-team', 'Private', 'Removes people', 'Yes', 'Last synced', '<time datetime="2030-01-15T09:30:00Z">', 'Status', 'OK', 'Added'], false);
        $more = InPlace::part($html, 'directorySyncHead');
        $this->assertStringContainsString('Stop syncing front-team?', $more);
        $this->assertStringContainsString('action="http://localhost/admin/directory-syncs/'.A::id('team').'"', $more);
    }

    public function test_save_sends_the_directory_chosen_with_the_tag_it_was_read_with_and_says_what_the_channel_now_follows(): void
    {
        $this->signInHolding([...self::MANAGES, 'messages.directorySync.edit']);
        $this->scriptChoices();
        $page = url('/admin/directory-syncs/'.A::id('team'));
        $this->api->respond('PATCH', self::CHANNELS.'/'.A::id('team'), 200, self::channel('team', 'front-team', ['set' => 'onPlan', 'record' => ['id' => A::id('monthly'), 'etag' => '"r1bbe16f29809534cfd4d8611e062fec6"', 'name' => 'Monthly plan']]));

        $this->from($page)->patch('/admin/directory-syncs/'.A::id('team'), ['etag' => self::TAG, 'drawn' => '["roleHolders","'.A::id('front').'"]', 'set' => 'onPlan', 'planId' => A::id('monthly'), 'roleId' => A::id('front')])
            ->assertRedirect($page);

        $sent = $this->api->callsTo('PATCH', self::CHANNELS.'/'.A::id('team'));
        $this->assertSame(['peopleSet' => ['set' => 'onPlan', 'recordId' => A::id('monthly')]], $sent[0]['body']);
        $this->assertSame(self::TAG, $sent[0]['headers']['If-Match'] ?? null);
        $this->assertSame('Sync saved', session(AdminFeedback::DONE));
    }

    public function test_a_person_who_may_view_and_not_change_a_directory_sync_sees_its_fields_save_and_stop_syncing_disabled(): void
    {
        $script = function (): void {
            $this->scriptChoices();
            $this->api->respond('GET', self::CHANNELS.'/'.A::id('team'), 200, self::channel('team', 'front-team', self::FRONT));
        };
        $this->signInHolding(['messages.directorySync.view', 'messages.peopleSet.view']);
        $script();

        $html = (string) $this->get('/admin/directory-syncs/'.A::id('team'))->assertOk()->getContent();

        $head = InPlace::part($html, 'directorySyncHead');
        InPlace::assertDisabledIn($head, 'save');
        InPlace::assertDisabledIn($head, 'stopDirectorySync');
        $this->assertStringContainsString('<fieldset disabled data-testid="directorySyncFields">', $html);
        $this->assertControlsDisabledNotLeftOut('/admin/directory-syncs/'.A::id('team'), [PermissionKey::MessagesDirectorySyncView, PermissionKey::MessagesPeopleSetView], $script, ['discard', 'discardItem']);
    }

    /**
     * Script the reads the form makes of the sets and their records, for every call.
     */
    private function scriptChoices(): void
    {
        $this->api->fallback('GET', '/api/v1/peopleSets', 200, A::list([
            ['etag' => '"r39e81ac4d303a6e9f1e4f0dd0a0e5298"', 'set' => 'goodStandingOrGrace', 'recordType' => null, 'words' => 'members'],
            ['etag' => '"rc07e42e5e79b62de356f3ea6a21edc1d"', 'set' => 'onPlan', 'recordType' => 'plan', 'words' => 'members on one plan'],
            ['etag' => '"rf6b95ffc0cc224c256dbcac8980909d0"', 'set' => 'roleHolders', 'recordType' => 'role', 'words' => 'the holders of one role'],
        ]));
        $this->api->fallback('GET', '/api/v1/plans', 200, A::list([
            ['id' => A::id('monthly'), 'etag' => '"r1bbe16f29809534cfd4d8611e062fec6"', 'name' => 'Monthly plan', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
                'gracePeriodSeconds' => 1209600, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => []],
        ]));
        $this->api->fallback('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Front desk')]));
    }

    /**
     * The sets of people as listPeopleSets answers them.
     *
     * @return list<array<string, mixed>>
     */
    private static function sets(): array
    {
        return [
            ['etag' => '"r39e81ac4d303a6e9f1e4f0dd0a0e5298"', 'set' => 'goodStandingOrGrace', 'recordType' => null, 'words' => 'members'],
            ['etag' => '"rc07e42e5e79b62de356f3ea6a21edc1d"', 'set' => 'onPlan', 'recordType' => 'plan', 'words' => 'members on one plan'],
            ['etag' => '"rf6b95ffc0cc224c256dbcac8980909d0"', 'set' => 'roleHolders', 'recordType' => 'role', 'words' => 'the holders of one role'],
            ['etag' => '"rbd51165ec69a254bf533cd0894180052"', 'set' => 'instructors', 'recordType' => null, 'words' => 'instructors'],
        ];
    }

    /**
     * A directory sync as the API answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name at the chat service.
     * @param  array<string, mixed>  $peopleSet  The set it follows, with its record.
     * @param  bool  $private  Whether it is private.
     * @param  bool  $removesPeople  Whether it removes the people who leave its set.
     * @param  ?string  $syncedAt  When its last run finished; null before the first.
     * @param  ?string  $problem  What stopped its last run; null for nothing.
     * @return array<string, mixed>
     */
    private static function channel(string $word, string $name, array $peopleSet, bool $private = false, bool $removesPeople = true, ?string $syncedAt = null, ?string $problem = null): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r69637227f3e16dffeec4aed172e7ba4d"', 'plugin' => ['id' => A::id('chatPlugin'), 'etag' => '"rf73ccbf5062489fa24d307e734050c83"', 'name' => 'Chat'], 'channelId' => 'C0'.strtoupper($word), 'channelName' => $name, 'channelPrivate' => $private, 'peopleSet' => $peopleSet,
            'removesPeople' => $removesPeople, 'syncedAt' => $syncedAt, 'problem' => $problem, 'createdAt' => A::MOMENT,
        ];
    }

    /**
     * A chat service that syncs channels, as listDirectorySyncTransports answers it.
     *
     * @param  string  $word  The word its plugin's id is made from.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private static function service(string $word, string $name): array
    {
        return ['etag' => '"r5e7a1c2b3d4e5f60718293a4b5c6d7e8"', 'pluginId' => A::id($word), 'name' => $name];
    }

    /**
     * A channel as listChatChannels answers it.
     *
     * @param  string  $channelId  The chat service's id for it.
     * @param  string  $name  Its name there.
     * @param  ?string  $directorySyncId  The directory sync it is here; null for none.
     * @param  bool  $private  Whether it is private.
     * @param  string  $plugin  The word its plugin's id is made from.
     * @return array<string, mixed>
     */
    private static function chat(string $channelId, string $name, ?string $directorySyncId = null, bool $private = false, string $plugin = 'chatPlugin'): array
    {
        return ['etag' => '"r402f38ad07a4f44709ed2760d1dae640"', 'plugin' => ['id' => A::id($plugin), 'etag' => '"rad99a1ffef5867ab5b7367bcabde692a"', 'name' => $plugin === 'chatPlugin' ? 'Chat' : 'Other chat'], 'channelId' => $channelId, 'name' => $name, 'private' => $private, 'directorySyncId' => $directorySyncId];
    }
}
