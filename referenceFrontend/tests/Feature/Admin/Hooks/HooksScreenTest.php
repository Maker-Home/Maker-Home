<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Hooks;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Hooks\IncomingWebhookList;
use App\Http\Controllers\Admin\Hooks\ShowIncomingWebhook;
use App\Http\Controllers\Admin\Hooks\ShowWebhookDelivery;
use App\Http\Controllers\Admin\Hooks\WebhookDeliveryList;
use App\Http\Controllers\Admin\Hooks\WebhookSubscriptionList;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The hooks and webhooks screens (docs/design.md ADM-5, INT-8, INT-9, OPS-13): outgoing subscriptions
 * listed; the delivery log read under the list's bar, with the webhook a subscription sets said in a line, and
 * a delivery's page, resent; incoming webhooks listed under the bar, with the plugins read once, and a
 * message's page, retried and given up; the built-in views; the reauthentications these operations ask for;
 * each refusal in the API's words; and nothing offered to a person without the permission. A subscription's
 * page, New webhook and the stepping of the three pages are {@see WebhookPagesTest}.
 */
final class HooksScreenTest extends IntegrationScreenTestCase
{
    use HookAnswers;

    public function test_the_subscriptions_are_listed_with_a_new_one_offered_and_paged_on(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView, PermissionKey::SystemWebhookSubscriptionCreate, PermissionKey::SystemWebhookSubscriptionDelete, PermissionKey::SystemWebhookSubscriptionEdit, PermissionKey::SystemWebhookDeliveryView, PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 200, ['items' => [self::subscription()], 'previousCursor' => null, 'nextCursor' => 'nextSubscriptions']);

        $response = $this->get('/admin/webhooks');

        $response->assertOk();
        self::assertAnAdminPage($response);
        self::assertMenuOffers($response, 'Webhooks', true);
        foreach (['Outgoing webhooks', 'Webhook deliveries', 'Incoming webhooks'] as $entry) {
            self::assertMenuOffers($response, $entry, false);
        }
        $response->assertSee('data-testid="webhookPages"', false);
        $response->assertSeeInOrder(['https://hooks.example.org/in', 'Person created and Membership lapsed', self::shown('-90 minutes')]);
        $response->assertSee('href="http://localhost/admin/webhooks/new"', false);
        $response->assertSeeInOrder(['aria-label="Outgoing webhooks"', 'aria-current="page" >Webhooks</a>', '>Deliveries</a>'], false);
        $response->assertSee('href="http://localhost/admin/webhooks?cursor=nextSubscriptions"', false);
    }

    public function test_a_person_without_the_permissions_is_drawn_the_other_screens_and_adding_disabled(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView);
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $response = $this->get('/admin/webhooks');

        self::assertMenuOffers($response, 'Webhooks', true);
        $response->assertDontSee('href="http://localhost/admin/webhooks/new"', false);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="newSubscription">Add a webhook/', (string) $response->getContent());
        foreach (['Deliveries', 'Incoming'] as $tab) {
            $response->assertSee('<a class="opacity-50" aria-disabled="true" title="'.NoPermission::WORDS.'">'.$tab.'<span', false);
        }
        $response->assertDontSee('href="http://localhost/admin/webhookDeliveries"', false)->assertDontSee('href="http://localhost/admin/incomingWebhooks"', false);
    }

    public function test_the_pages_of_the_webhooks_drawn_with_their_view_permission_alone_leave_out_no_control(): void
    {
        $this->assertControlsDisabledNotLeftOut('/admin/webhooks', [PermissionKey::SystemWebhookSubscriptionView], function (): void {
            $this->api->answer('GET', '/api/v1/webhookSubscriptions', 200, ['items' => [self::subscription()], 'previousCursor' => null, 'nextCursor' => null]);
        });
        $this->assertControlsDisabledNotLeftOut('/admin/webhooks/'.self::SUBSCRIPTION_ID, [PermissionKey::SystemWebhookSubscriptionView], function (): void {
            $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        }, ['discard', 'discardItem']);
        $this->assertControlsDisabledNotLeftOut('/admin/webhookDeliveries', [PermissionKey::SystemWebhookDeliveryView], function (): void {
            $this->api->answer('GET', '/api/v1/webhookDeliveries', 200, ['items' => [self::delivery()], 'previousCursor' => null, 'nextCursor' => null]);
        });
        $this->assertControlsDisabledNotLeftOut('/admin/webhookDeliveries/'.self::DELIVERY_ID, [PermissionKey::SystemWebhookDeliveryView], function (): void {
            $this->api->answer('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID, 200, self::delivery());
        });
        $this->assertControlsDisabledNotLeftOut('/admin/incomingWebhooks/'.self::INCOMING_ID, [PermissionKey::SystemIncomingWebhookView], function (): void {
            $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['state' => 'failed', 'body' => '{}', 'mayBeGivenUp' => true]));
        });
    }

    public function test_the_api_refusing_the_list_is_shown_in_its_words(): void
    {
        $this->holding();
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 403, self::refusal('permissionMissing', 'You may not see the subscriptions.'));

        $response = $this->get('/admin/webhooks');

        $response->assertForbidden()->assertSee('You may not see the subscriptions.');
        self::assertMenuOffers($response, 'Webhooks', false);
    }

    public function test_a_subscription_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView);
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 404, self::refusal('notFound', 'There is no such subscription.'));

        $this->get('/admin/webhooks/'.self::SUBSCRIPTION_ID)->assertNotFound()->assertSee('There is no such subscription.');
    }

    public function test_the_hooks_screens_register_their_lists_declarations(): void
    {
        foreach ([WebhookSubscriptionList::declaration(), WebhookDeliveryList::declaration(), IncomingWebhookList::declaration()] as $list) {
            $this->assertEquals($list, app(ListRegistry::class)->named($list->routeName, $list->operation));
            $this->assertNotNull($list->neighbors, 'Each list is stepped through from its records\' pages.');
        }
    }

    public function test_the_delivery_log_draws_status_and_what_happened_on_the_bar_from_the_start_and_its_built_in_views(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->always('GET', '/api/v1/webhookDeliveries', 200, ['items' => [self::delivery()], 'previousCursor' => null, 'nextCursor' => null]);

        $plain = (string) $this->get('/admin/webhookDeliveries')->assertOk()->getContent();
        $failed = (string) $this->get('/admin/webhookDeliveries?state=failed')->assertOk()->getContent();

        $this->assertSame([['returnTotalSize' => 'true'], ['state' => 'failed', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/webhookDeliveries'), 'query'), 'Nothing narrows the list that its address does not say.');
        $called = array_values(array_unique(array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $this->api->calls)));
        sort($called);
        $this->assertSame(['GET /api/v1/organization', 'GET /api/v1/tokens/current', 'GET /api/v1/webhookDeliveries'], $called, 'The page asks for the list and for its frame alone.');
        $form = self::between($plain, '<form method="get" action="http://localhost/admin/webhookDeliveries"', '</form>');
        foreach (['state' => 'Status', 'hookName' => 'What happened'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertMatchesRegularExpression('#name="state" value="delivered"\s*>\s*<span>Delivered</span>#', $form);
        $this->assertMatchesRegularExpression('#name="hookName" value="person.created"\s*>\s*<span>Person created</span>#', $form, 'What happened in the words the rows read.');
        $this->assertStringNotContainsString('data-testid="addFilter"', $form, 'Every filter is shown from the start.');
        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $views);
        $at = 0;
        foreach (['?state=waiting&amp;view=built-in-waiting" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Waiting', '?state=delivered&amp;view=built-in-delivered" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Delivered', '?state=failed&amp;view=built-in-failed" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Failed'] as $view) {
            $here = strpos($views, '<a class="dropdown-item" href="http://localhost/admin/webhookDeliveries'.$view.'<span class="mh-bar__builtIn" title="Built-in view.');
            $this->assertNotFalse($here, $view);
            $this->assertGreaterThan($at, $here);
            $at = $here;
        }
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Failed<', $failed);
        foreach (['data-testid="saveAsNewView"', 'data-testid="chips"', 'deliveryFilters', '>Show all<'] as $none) {
            $this->assertStringNotContainsString($none, $plain, 'No saved views, and nothing of the old filters.');
        }
    }

    public function test_the_delivery_log_sends_its_filters_and_pages_on(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->answer('GET', '/api/v1/webhookDeliveries', 200, ['items' => [self::delivery()], 'previousCursor' => null, 'nextCursor' => 'nextDeliveries']);

        $response = $this->get('/admin/webhookDeliveries?state=failed&hookName=person.created');

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder(['>Last attempt</th>', '>Last response</th>', '>Next attempt</th>'], false);
        $response->assertSeeInOrder(['person.created', 'Failed', '3', self::shown('-30 minutes'), '500']);
        $this->assertSame(['state' => 'failed', 'hookName' => 'person.created', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/webhookDeliveries')['query']);
        $response->assertSee('>Status: Failed<', false)->assertSee('>What happened: Person created<', false);
        $response->assertSee('href="http://localhost/admin/webhookDeliveries?state=failed&amp;hookName=person.created&amp;cursor=nextDeliveries"', false);
        $response->assertSee('href="http://localhost/admin/webhookDeliveries" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', false);
    }

    public function test_the_webhook_a_subscription_sets_is_said_in_a_line_carried_by_apply_and_kept_by_clear_all(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->always('GET', '/api/v1/webhookDeliveries', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/webhookDeliveries?state=failed&webhookSubscriptionId='.self::SUBSCRIPTION_ID)->assertOk()->getContent();

        $this->assertSame(['webhookSubscriptionId' => self::SUBSCRIPTION_ID, 'state' => 'failed', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/webhookDeliveries')['query']);
        $this->assertStringContainsString('<p class="mb-3" data-testid="oneSubscription">Showing only the deliveries to <a href="http://localhost/admin/webhooks/'.self::SUBSCRIPTION_ID.'">one outgoing webhook</a>. <a href="http://localhost/admin/webhookDeliveries?state=failed" data-mh-target="listElsewhere listBar listResults">Show all deliveries</a>.</p>', $html, 'Show all deliveries clears that filter alone.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/webhookDeliveries"', '</form>');
        $this->assertStringContainsString('<input type="hidden" name="webhookSubscriptionId" value="'.self::SUBSCRIPTION_ID.'">', $form, 'Apply carries it.');
        $this->assertStringNotContainsString('pill-webhookSubscriptionId', $html, 'It has no pill.');
        $this->assertStringContainsString('href="http://localhost/admin/webhookDeliveries?webhookSubscriptionId='.self::SUBSCRIPTION_ID.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html, 'Clear all keeps it.');
        $this->assertStringContainsString('href="http://localhost/admin/webhookDeliveries?state=waiting&amp;webhookSubscriptionId='.self::SUBSCRIPTION_ID.'&amp;view=built-in-waiting"', $html, 'A built-in view keeps it.');
        $this->assertStringContainsString('No results.', $html);
    }

    public function test_an_address_of_the_delivery_log_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);

        $this->get('/admin/webhookDeliveries?state=bogus&hookName=&webhookSubscriptionId=not-an-id&cursor=')->assertStatus(303)->assertRedirect('http://localhost/admin/webhookDeliveries');
        $this->get('/admin/webhookDeliveries?state=failed&status=failed')->assertStatus(303)->assertRedirect('http://localhost/admin/webhookDeliveries?state=failed');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/webhookDeliveries'), 'The list is asked only at the address as mended.');
    }

    public function test_a_refusal_of_the_delivery_log_is_shown_above_the_deliveries_under_the_bar(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->answer('GET', '/api/v1/webhookDeliveries', 400, self::refusal('malformed', 'There is no such subscription.', ['webhookSubscriptionId' => 'There is no such subscription.']));

        $html = (string) $this->get('/admin/webhookDeliveries?webhookSubscriptionId='.self::SUBSCRIPTION_ID)->assertStatus(400)->getContent();

        $this->assertLessThan(strpos($html, 'There is no such subscription.'), strpos($html, 'data-testid="listBar"'));
        $this->assertLessThan(strpos($html, 'There is no such subscription.'), strpos($html, 'id="deliveriesTitle"'));
        $this->assertStringNotContainsString('data-testid="noDeliveries"', $html);
    }

    public function test_the_delivery_log_asks_for_a_recent_reauthentication_and_comes_back_to_the_page(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->answer('GET', '/api/v1/webhookDeliveries', 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();

        $this->get('/admin/webhookDeliveries?state=failed')->assertStatus(403)->assertSee('data-testid="confirmDialog"', false)->assertSee('action="/confirm"', false);
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['listWebhookDeliveries', []], [$body['operationId'], $body['pathParameters']]);
        $state = $this->askedState();

        $this->confirmThePage()->assertRedirect('/admin/webhookDeliveries?state=failed');
        $this->api->answer('GET', '/api/v1/webhookDeliveries', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->get('/admin/webhookDeliveries?state=failed')->assertOk()->assertSee('No results.')->assertDontSee('data-testid="confirmDialog"', false);
        $this->post('/confirm', [Reauthentications::STATE_FIELD => $state])->assertStatus(409);
    }

    public function test_one_delivery_shows_what_was_sent_and_replays(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView, PermissionKey::SystemWebhookDeliveryReplay);
        $this->api->answer('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID, 200, self::delivery(['body' => [
            'id' => 'HookId0000000000000001', 'name' => 'person.created', 'version' => 1, 'happenedAt' => self::at('-40 minutes'),
            'ids' => ['personId' => 'PersonId00000000000001'], 'changedFields' => ['name'],
        ]]));

        $response = $this->get('/admin/webhookDeliveries/'.self::DELIVERY_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('HookId0000000000000001')->assertSee('Person: <code>PersonId00000000000001</code>', false);
        $response->assertSee('<dt class="col-5">Last response</dt>', false);
        $response->assertSee('data-testid="replayForm"', false);
        $this->api->answer('POST', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/replay', 202, self::delivery(['state' => 'waiting']));

        $this->post('/admin/webhookDeliveries/'.self::DELIVERY_ID.'/replays')
            ->assertRedirect('http://localhost/admin/webhookDeliveries/'.self::DELIVERY_ID)
            ->assertSessionHas('admin.done', 'The message will be resent shortly, with the same id as before.');
    }

    public function test_a_delivery_is_drawn_resend_disabled_without_the_permission(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->answer('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID, 200, self::delivery());

        $html = (string) $this->get('/admin/webhookDeliveries/'.self::DELIVERY_ID)->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<form [^>]*data-testid="replayForm"/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="replayForm">Resend/', $html);
    }

    public function test_resend_in_place_redraws_the_head_and_the_attempts_and_says_so(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView, PermissionKey::SystemWebhookDeliveryReplay);
        $page = 'http://localhost/admin/webhookDeliveries/'.self::DELIVERY_ID;
        $this->api->answer('POST', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/replay', 202, self::delivery(['state' => 'waiting']));

        $this->call('POST', '/admin/webhookDeliveries/'.self::DELIVERY_ID.'/replays', [], [], [], InPlace::pressed(ShowWebhookDelivery::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/replay'));
        $this->api->answer('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID, 200, self::delivery(['state' => 'waiting', 'attempts' => 0]));
        $html = (string) $this->get($page, InPlace::read(ShowWebhookDelivery::PARTS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowWebhookDelivery::PARTS);
        $this->assertStringContainsString('data-testid="deliveryState"', $parts['deliveryHead']);
        $this->assertStringContainsString('data-mh-target="'.ShowWebhookDelivery::PARTS.'" data-testid="replayForm"', $parts['deliveryHead']);
        $this->assertStringContainsString('<dd class="col-7">0</dd>', $parts['deliveryAttempts']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The message will be resent shortly, with the same id as before.</div>', $html);
    }

    public function test_resend_is_drawn_disabled_inside_the_head_without_the_permission(): void
    {
        $this->holding(PermissionKey::SystemWebhookDeliveryView);
        $this->api->answer('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID, 200, self::delivery());

        $head = InPlace::part((string) $this->get('/admin/webhookDeliveries/'.self::DELIVERY_ID)->assertOk()->getContent(), 'deliveryHead');

        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="replayForm">Resend/', $head);
    }

    public function test_the_incoming_webhooks_are_listed_with_their_filters(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 200, ['items' => [self::incoming()], 'previousCursor' => null, 'nextCursor' => null, 'waitingForSender' => 0, 'waitingForSenderSince' => null]);

        $response = $this->get('/admin/incomingWebhooks?pluginId=PluginId00000000000001&state=refused');

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSeeInOrder([self::shown('-5 minutes'), 'A plugin you may not see', 'Rejected', '1', 'The signature did not match.']);
        $response->assertDontSee('data-testid="waitingForSender"', false);
        $this->assertSame(['pluginId' => 'PluginId00000000000001', 'state' => 'refused', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/incomingWebhooks')['query']);
    }

    public function test_the_incoming_log_draws_status_and_plugin_from_the_start_its_built_in_views_and_the_plugins_read_once(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemPluginView, PermissionKey::SystemPluginFaultView, PermissionKey::SystemPluginSettingView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 200, ['items' => [self::incoming()], 'previousCursor' => null, 'nextCursor' => null, 'waitingForSender' => 0, 'waitingForSenderSince' => null]);
        $this->api->always('GET', '/api/v1/plugins', 200, ['items' => [self::receivingPlugin(), self::receivingPlugin('PluginId00000000000002', 'Sample mailer', false)], 'previousCursor' => null, 'nextCursor' => null]);

        $html = (string) $this->get('/admin/incomingWebhooks?state=refused')->assertOk()->getContent();

        $this->assertSame(['state' => 'refused', 'returnTotalSize' => 'true'], $this->onlyCallTo('GET', '/api/v1/incomingWebhooks')['query']);
        $this->assertSame(['limit' => '200'], $this->onlyCallTo('GET', '/api/v1/plugins')['query'], 'The plugins are read once for the page.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/incomingWebhooks"', '</form>');
        $this->assertMatchesRegularExpression('#data-testid="pill-state".*?<summary class="btn mh-btn--soft mh-pill mh-pill--set"\s+aria-current="true"\s*>Status: Rejected<#s', $form);
        $this->assertMatchesRegularExpression('#data-testid="pill-pluginId".*?<summary class="btn mh-btn--soft mh-pill">Plugin<#s', $form, 'Plugin is shown, not set.');
        $this->assertStringContainsString('data-testid="showChoices-pluginId"', $form, 'The plugins to choose among are fetched when the pill is opened.');
        $choices = (string) $this->get('/admin/listViews/choices?from='.rawurlencode('/admin/incomingWebhooks').'&field=pluginId')->assertOk()->getContent();
        $this->assertStringContainsString('data-value="PluginId00000000000001" data-testid="listChoice">Sample chat</a>', $choices, 'A plugin that receives calls is a choice.');
        $this->assertStringNotContainsString('Sample mailer', $choices, 'A plugin with no incoming webhook address is not.');
        $this->assertSeeInOrderOf($html, [self::shown('-5 minutes'), 'Sample chat', 'Rejected'], 'The rows name each plugin from the same read.');
        $views = self::between($html, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Rejected<', $views);
        foreach (['waiting' => 'Waiting', 'processed' => 'Processed', 'failed' => 'Failed', 'refused' => 'Rejected'] as $state => $name) {
            $this->assertMatchesRegularExpression('#<a class="dropdown-item( active)?" href="http://localhost/admin/incomingWebhooks\?state='.$state.'&amp;view=built-in-'.strtolower($name).'" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn"(\s+aria-current="true")?>'.$name.'<span class="mh-bar__builtIn" title="Built-in view\.#', $views);
        }
        foreach (['incomingFilters', 'data-testid="chips"', '>Show all<', 'data-testid="saveAsNewView"'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'Nothing of the old filters.');
        }
    }

    public function test_a_person_who_may_not_see_plugins_is_offered_any_alone(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 200, ['items' => [self::incoming()], 'previousCursor' => null, 'nextCursor' => null, 'waitingForSender' => 0, 'waitingForSenderSince' => null]);

        $html = (string) $this->get('/admin/incomingWebhooks')->assertOk()->getContent();

        $pill = self::between($html, 'data-testid="pill-pluginId"', '</details>');
        $this->assertSame(1, substr_count($pill, 'name="pluginId"'), 'Plugin offers Any alone.');
        $this->assertMatchesRegularExpression('#name="pluginId" value=""\s*checked\s*>\s*<span>Any</span>#', $pill);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plugins'), 'The plugins are not asked of a person who may not see them.');
        $this->assertStringContainsString('A plugin you may not see', $html);
    }

    public function test_a_refusal_of_the_incoming_log_is_shown_above_the_messages_under_the_bar(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 400, self::refusal('malformed', 'Check the filters.', ['pluginId' => 'There is no such plugin.']));

        $response = $this->get('/admin/incomingWebhooks?pluginId=PluginId00000000000009');

        $response->assertStatus(400);
        self::assertAnAdminPage($response);
        $html = (string) $response->getContent();
        $this->assertLessThan(strpos($html, 'Check the filters.'), strpos($html, 'data-testid="listBar"'), 'The bar stays above, to change the filter.');
        $this->assertLessThan(strpos($html, 'Check the filters.'), strpos($html, 'id="callsTitle"'));
        $this->assertStringNotContainsString('is-invalid', $html, 'No field of the old form is marked.');
    }

    public function test_the_calls_waiting_for_a_sender_that_could_not_be_asked_are_counted_with_since_when(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 200, ['items' => [self::incoming()], 'previousCursor' => null, 'nextCursor' => null, 'waitingForSender' => 4, 'waitingForSenderSince' => self::at('-3 hours')]);

        $response = $this->get('/admin/incomingWebhooks');

        $response->assertOk()->assertSee('data-testid="waitingForSender"', false);
        $response->assertSeeInOrder(['4 messages are waiting since', self::shown('-3 hours'), 'because the system that sent it could not be reached to verify it.']);
        self::assertAnAdminPage($response);
    }

    public function test_one_incoming_webhook_shows_its_message_as_plain_text_and_replays(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay, PermissionKey::SystemIncomingWebhookReplay);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['state' => 'processed', 'proven' => true, 'body' => '{"note":"<script>alert(1)</script>"}']));

        $response = $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID);

        $response->assertOk();
        self::assertAnAdminPage($response);
        $response->assertSee('{&quot;note&quot;:&quot;&lt;script&gt;alert(1)&lt;/script&gt;&quot;}', false)->assertSee('The message as it arrived')->assertSee('data-testid="replayForm"', false);
        $this->api->answer('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/replay', 202, self::incoming(['state' => 'waiting']));

        $this->post('/admin/incomingWebhooks/'.self::INCOMING_ID.'/replays')
            ->assertSessionHas('admin.done', 'The message will be retried shortly.');
    }

    public function test_a_failed_call_can_be_given_up_behind_a_confirm_that_says_what_it_throws_away(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay, PermissionKey::SystemIncomingWebhookReplay);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['etag' => '"r30391d62d272eaeed88f5f0cce080bfd"', 'state' => 'failed', 'lastError' => 'The member it names is not on record.', 'body' => '{}', 'proven' => true, 'mayBeGivenUp' => true]));

        $response = $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk();

        self::assertAnAdminPage($response);
        $more = InPlace::part((string) $response->getContent(), 'incomingHead');
        $this->assertMatchesRegularExpression('#data-testid="more".*data-testid="refuseForm"\s*>\s*<summary class="dropdown-item text-danger">Give it up</summary>#s', $more, 'Give it up stands in More.');
        $response->assertSee('action="http://localhost/admin/incomingWebhooks/'.self::INCOMING_ID.'/refusals"', false);
        $response->assertSee('The message is marked rejected and nothing is done with it.')->assertSee('Later messages about the same record are waiting behind this one.');
        $response->assertDontSee('data-bs-toggle="modal"', false);
        $response->assertDontSee('data-testid="refuseClears"', false);
        $this->api->answer('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/refuse', 200, self::incoming(['state' => 'refused', 'lastError' => 'Given up by an admin.']));

        $this->post('/admin/incomingWebhooks/'.self::INCOMING_ID.'/refusals')
            ->assertRedirect('http://localhost/admin/incomingWebhooks/'.self::INCOMING_ID)
            ->assertSessionHas('admin.done', 'The message was given up. Later messages about the same record no longer wait for it.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/refuse'));
    }

    public function test_giving_up_in_place_redraws_the_head_without_it_the_processing_and_the_message(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay, PermissionKey::SystemIncomingWebhookReplay);
        $page = 'http://localhost/admin/incomingWebhooks/'.self::INCOMING_ID;
        $this->api->answer('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/refuse', 200, self::incoming(['state' => 'refused', 'lastError' => 'Given up by an admin.']));

        $this->call('POST', '/admin/incomingWebhooks/'.self::INCOMING_ID.'/refusals', [], [], [], InPlace::pressed(ShowIncomingWebhook::PARTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $page);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['state' => 'refused', 'lastError' => 'Given up by an admin.', 'bodyClearedAt' => self::at('-1 minute')]));
        $html = (string) $this->get($page, InPlace::read(ShowIncomingWebhook::PARTS))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowIncomingWebhook::PARTS);
        $this->assertStringNotContainsString('refuseForm', $parts['incomingHead']);
        $this->assertStringNotContainsString('replayForm', $parts['incomingHead']);
        $this->assertStringContainsString('Given up by an admin.', $parts['incomingProcessing']);
        $this->assertStringContainsString('data-testid="messageNotKept"', $parts['incomingMessage']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The message was given up. Later messages about the same record no longer wait for it.</div>', $html);
    }

    public function test_a_call_waiting_for_a_sender_that_could_not_be_asked_can_be_given_up_behind_a_confirm_that_says_it_cannot_be_processed_again(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay, PermissionKey::SystemIncomingWebhookReplay);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['etag' => '"r54f40a1dbf1a6bd2c18c74e5edf7c4d6"', 'state' => 'waiting', 'attempts' => 5, 'lastError' => 'Not yet proven: the sender could not be reached.', 'body' => '{}', 'mayBeGivenUp' => true]));

        $response = $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk();

        $response->assertSee('data-testid="refuseForm"', false)->assertSee('data-testid="refuseClears"', false)
            ->assertSee('What was kept of it is deleted, because nobody has shown it came from its sender')->assertSee('It cannot be retried.')
            ->assertDontSee('You can still process it again from this page.');
    }

    public function test_a_call_of_which_nothing_is_kept_says_why_and_offers_no_replay(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay, PermissionKey::SystemIncomingWebhookReplay);
        $cleared = self::at('-1 hour');
        foreach ([
            'Nothing of this message is kept, because it was rejected. It cannot be retried.' => self::incoming(),
            'once it was resolved, so it cannot be retried.' => self::incoming(['state' => 'processed', 'proven' => true, 'bodyClearedAt' => $cleared]),
            'The kept message cannot be read with the keys the server holds now.' => self::incoming(['etag' => '"r30391d62d272eaeed88f5f0cce080bfd"', 'state' => 'failed', 'proven' => true, 'keptUnreadable' => true, 'mayBeGivenUp' => true]),
        ] as $words => $call) {
            $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, $call);

            $response = $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk();

            $response->assertSee('data-testid="messageNotKept"', false)->assertSee($words)->assertDontSee('data-testid="replayForm"', false)->assertDontSee('The API did not send the message.');
        }
        $response->assertSee('data-testid="refuseClears"', false);
    }

    public function test_giving_up_is_offered_only_where_the_api_says_the_call_can_be_given_up_and_a_refusal_is_shown_in_its_words(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay, PermissionKey::SystemIncomingWebhookReplay);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['etag' => '"r30391d62d272eaeed88f5f0cce080bfd"', 'state' => 'failed', 'lastError' => null, 'body' => '{}', 'proven' => true]));
        $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk()->assertDontSee('data-testid="refuseForm"', false);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['state' => 'processed', 'lastError' => null, 'body' => '{}']));
        $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk()->assertDontSee('data-testid="refuseForm"', false);
        $this->api->answer('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/refuse', 409, self::refusal('notFailed', 'Only a call that failed can be given up.'));

        $this->post('/admin/incomingWebhooks/'.self::INCOMING_ID.'/refusals')
            ->assertRedirect('http://localhost/admin/incomingWebhooks/'.self::INCOMING_ID)
            ->assertSessionHas('admin.refusal', ['code' => 'notFailed', 'message' => 'Only a call that failed can be given up.', 'fields' => []]);
    }

    public function test_retrying_and_giving_up_are_drawn_disabled_for_a_person_who_may_not_replay(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['state' => 'failed', 'body' => '{}', 'mayBeGivenUp' => true]));

        $html = (string) $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('/<(form|details) [^>]*data-testid="(replayForm|refuseForm)"/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="replayForm">Retry/', $html);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")? title="[^"]*" data-testid="refuseForm">Give it up/', $html);
    }

    public function test_reading_an_incoming_webhook_asks_for_a_recent_reauthentication_for_that_call(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();

        $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertStatus(403)->assertSee('data-testid="confirmDialog"', false);
        $body = $this->onlyCallTo('POST', '/api/v1/frontendReauthentications')['body'];
        $this->assertIsArray($body);
        $this->assertSame(['readIncomingWebhook', ['incomingWebhookId' => self::INCOMING_ID]], [$body['operationId'], $body['pathParameters']]);
    }

    public function test_a_reauthentication_the_api_will_not_ask_for_is_shown_as_its_refusal(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView);
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 403, self::reauthenticationNeeded());
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 422, self::refusal('noReauthenticationAsked', 'This action does not ask you to prove it is you.'));

        $this->get('/admin/incomingWebhooks')->assertStatus(422)->assertSee('This action does not ask you to prove it is you.')->assertDontSee('data-testid="confirmDialog"', false);
    }

    /**
     * A plugin, as `listPlugins` answers it: one that receives calls, or one with no incoming webhook address.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @param  bool  $receives  Whether it has an incoming webhook address.
     * @return array<string, mixed>
     */
    private static function receivingPlugin(string $id = 'PluginId00000000000001', string $name = 'Sample chat', bool $receives = true): array
    {
        return PluginAnswers::withSettings([
            'id' => $id,
            'etag' => '"rdc2917264c2d7d510abe2b44db545cf6"',
            'name' => $name,
            'capability' => 'messageTransportInterface',
            'interfaceVersion' => '1.0',
            'accessRuleVersion' => null,
            'state' => 'inUse',
            'fits' => true,
            'unfitReason' => null,
            'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => null,
            'incomingWebhookAddress' => $receives ? 'https://server.mh.test/api/v1/plugins/'.$id.'/incomingWebhooks' : null,
            'listensTo' => [],
            'recentFaultCount' => 0,
        ]);
    }

    /**
     * Assert that texts stand in a page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $texts  The texts.
     * @param  string  $message  What it shows.
     */
    private function assertSeeInOrderOf(string $html, array $texts, string $message): void
    {
        $at = 0;
        foreach ($texts as $text) {
            $here = strpos($html, $text, $at);
            $this->assertNotFalse($here, $message.' '.$text);
            $at = $here + strlen($text);
        }
    }

    /**
     * The part of a page from one text to the next text after it.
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
