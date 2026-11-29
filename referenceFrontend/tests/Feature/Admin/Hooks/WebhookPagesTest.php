<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Hooks;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Hooks\AddWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\ChangeWebhookSubscription;
use App\Http\Controllers\Admin\Hooks\PersonalDataTick;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Kit\NoPermission;
use Dom\HTMLDocument;
use Psr\Log\LoggerInterface;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;

/**
 * The webhooks' pages (docs/design.md INT-8, INT-9, OPS-13, ADM-1, D317): a subscription's page is its form,
 * stepping through the list of outgoing webhooks (readWebhookSubscriptionNeighbors), whose Save sends what the
 * old form sent, with the page's tag, only what changed and nothing for a form sent as drawn; a new URL answers
 * with its signing secret, shown once on a whole page kept nowhere, also after the dialog that confirms it is
 * you, which stands over the page; a refusal comes back to the page with what was typed; Remove the webhook
 * leads back to where the page was opened from; without a permission each control is disabled with the kit's
 * words, the personal-data tick too where the person is known not to hold the export permission. New webhook
 * opens in a modal that posts to its own address and shows the secret once. A delivery's page and an incoming
 * webhook's page step through their logs as filtered, a delivery's within its subscription, their acts keeping
 * where the page was opened from. No test prints a secret: each is a constant, compared by value.
 */
final class WebhookPagesTest extends IntegrationScreenTestCase
{
    use HookAnswers;

    /** A signing secret as the API makes one. */
    private const string SECRET = 'whsec_s3cretShownOnceAndNeverAgain';

    /** The subscription's version tag, as the sample answers it. */
    private const string DRAWN_TAG = '"ra5cd3fe860148521a1e8d7519b71cfd9"';

    /** Every permission the subscription's page and its acts ask. */
    private const array MANAGES = [
        PermissionKey::SystemWebhookSubscriptionView, PermissionKey::SystemWebhookSubscriptionCreate, PermissionKey::SystemWebhookSubscriptionEdit,
        PermissionKey::SystemWebhookSubscriptionDelete, PermissionKey::SystemWebhookDeliveryView, PermissionKey::ReportsReportRunExportPersonalData,
    ];

    /** The page of the sample subscription. */
    private const string PAGE = '/admin/webhooks/'.self::SUBSCRIPTION_ID;

    /**
     * A record's place in its list as the API answers it: second of three.
     *
     * @param  string  $prefix  The start of the neighbors' ids.
     * @return array<string, mixed>
     */
    private static function neighbors(string $prefix): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => str_pad($prefix.'Newer', 22, '0'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'The newer one'],
            'next' => ['id' => str_pad($prefix.'Older', 22, '0'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'The older one'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }

    public function test_the_list_leads_to_each_subscription_with_its_address_and_the_page_is_its_form_stepping_through_the_list(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 200, ['items' => [self::subscription()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->answer('GET', self::SUBSCRIPTION_PATH.'/neighbors', 200, self::neighbors('Subscription'));
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/webhooks');

        $list = (string) $this->get('/admin/webhooks')->assertOk()->getContent();
        $response = $this->get(self::PAGE.'?'.$kept)->assertOk();
        $html = (string) $response->getContent();

        self::assertAnAdminPage($response);
        $this->assertStringContainsString('href="'.url(self::PAGE).'?'.$kept.'">https://hooks.example.org/in</a>', $list, 'A row leads to the page with the list\'s address.');
        $this->assertSame([], $this->api->callsTo('GET', self::SUBSCRIPTION_PATH.'/neighbors')[0]['query'], 'The list takes no filter, so none is sent.');
        $head = InPlace::part($html, 'subscriptionHead');
        $this->assertStringContainsString('href="'.url('/admin/webhooks/'.str_pad('SubscriptionNewer', 22, '0')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/webhooks/'.str_pad('SubscriptionOlder', 22, '0')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('data-testid="save"', $head);
        $this->assertStringContainsString('Remove the webhook', $head);
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $head, 'One section: the head draws no links.');
        $this->assertSame(1, substr_count($html, 'No personal data: record ids and field names only'), 'Whether it carries personal data is said once, in the head.');
        $this->assertDoesNotMatchRegularExpression('#>\s*Edit\b#', $html, 'No Edit: the page is the form.');
        $details = InPlace::part($html, 'subscriptionDetails');
        $this->assertMatchesRegularExpression('#<form id="subscriptionForm" class="mh-record__form" method="post" action="'.preg_quote(url(self::PAGE).'?'.$kept, '#').'"\s+data-mh-shown-once#', $details, 'Save is sent as a page to the page\'s own address, keeping where it was opened from.');
        $this->assertStringContainsString('<input type="hidden" name="'.ListAddress::FIELD.'" value="/admin/webhooks">', $details, 'The form carries where it was opened from, for the dialog.');
        $this->assertStringContainsString('A new URL gets a new signing secret, shown once. You may be asked to confirm it is you.', $details, 'The page says so before the save.');
        $this->assertStringNotContainsString('<h2 class="mh-record-section__title"', $details, 'One card, its own heading.');
        $fields = self::fieldsOf($html, 'subscriptionForm');
        $this->assertSame(['https://hooks.example.org/in', ['person.created', 'membership.lapsed']], [$fields['address'] ?? null, $fields['hooks'] ?? null]);
        $this->assertArrayNotHasKey('carriesPersonalData', $fields, 'The tick is drawn as the subscription stands: not ticked.');
        $this->assertSeeInOrderOf($details, ['>Added<', '>Changed<', '>Last delivered<', self::shown('-90 minutes'), 'href="http://localhost/admin/webhookDeliveries?webhookSubscriptionId='.self::SUBSCRIPTION_ID.'"', 'See its deliveries']);

        $this->api->answer('GET', '/api/v1/webhookSubscriptions/'.self::SUBSCRIPTION_ID, 200, self::subscription());
        $elsewhere = InPlace::part((string) $this->get(self::PAGE.'?'.ListAddress::FIELD.'='.rawurlencode('https://elsewhere.example/admin/webhooks'))->assertOk()->getContent(), 'subscriptionHead');
        $this->assertStringContainsString('href="'.url('/admin/webhooks').'"', $elsewhere, 'Back leads to the list, not to a place the page does not believe.');
        $this->assertStringNotContainsString('href="https://elsewhere.example', $elsewhere);
    }

    public function test_save_sends_what_changed_with_the_pages_tag_keeping_where_it_was_opened_from_and_a_form_sent_as_drawn_sends_nothing(): void
    {
        $this->holding(...self::MANAGES);
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/webhooks');
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->always('GET', self::SUBSCRIPTION_PATH.'/neighbors', 200, self::neighbors('Subscription'));
        $drawn = self::fieldsOf((string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent(), 'subscriptionForm');

        $this->patch(self::PAGE.'?'.$kept, $drawn)->assertRedirect(url(self::PAGE).'?'.$kept)->assertSessionHas(AdminFeedback::DONE, 'Nothing was changed.');
        $this->assertSame([], $this->api->callsTo('PATCH', self::SUBSCRIPTION_PATH));

        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 200, ['webhookSubscription' => self::subscription(['hooks' => ['person.created']])]);
        $this->patch(self::PAGE.'?'.$kept, ['hooks' => ['person.created']] + $drawn)
            ->assertRedirect(url(self::PAGE).'?'.$kept)->assertSessionHas(AdminFeedback::DONE, 'The webhook was saved.');

        $sent = $this->onlyCallTo('PATCH', self::SUBSCRIPTION_PATH);
        $this->assertSame(['hooks' => ['person.created']], $sent['body'], 'Only what changed is sent.');
        $this->assertSame(self::DRAWN_TAG, $sent['headers']['If-Match'] ?? null, 'With the tag the page was drawn with.');
    }

    public function test_a_change_made_by_another_admin_since_the_page_was_drawn_is_not_put_back(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $drawn = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'subscriptionForm');
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription(['carriesPersonalData' => true, 'hooks' => ['person.created']]));
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 200, ['webhookSubscription' => self::subscription()]);

        $this->patch(self::PAGE, ['hooks' => ['membership.lapsed', 'person.created', 'person.updated']] + $drawn);

        $this->assertSame(['hooks' => ['membership.lapsed', 'person.created', 'person.updated']], $this->onlyCallTo('PATCH', self::SUBSCRIPTION_PATH)['body']);
    }

    public function test_a_refused_change_comes_back_to_the_page_with_what_was_typed_its_field_marked_and_its_changes_not_saved(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 422, self::refusal('exportPermissionNeeded', 'Carrying personal data needs the permission to export it.', ['carriesPersonalData' => 'You may not export personal data.']));
        $drawn = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'subscriptionForm');

        $this->from(url(self::PAGE))->patch(self::PAGE, ['hooks' => ['membership.lapsed'], 'carriesPersonalData' => '1'] + $drawn)->assertRedirect(url(self::PAGE));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('Carrying personal data needs the permission to export it.', $html);
        $details = InPlace::part($html, 'subscriptionDetails');
        $this->assertStringContainsString('You may not export personal data.', $details);
        $this->assertStringContainsString('value="membership.lapsed" checked', $details);
        $this->assertStringNotContainsString('value="person.created" checked', $details);
        $this->assertStringContainsString('name="carriesPersonalData" value="1" checked', $details);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'subscriptionHead'), 'The head starts with its changes not saved.');
    }

    public function test_a_change_since_the_page_was_drawn_is_refused_and_the_page_is_drawn_again_from_the_webhook_as_it_stands_with_what_was_typed(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription(['etag' => '"r0000000000000000000000000000beef"', 'address' => 'https://moved.example.org/in']));
        $drawn = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'subscriptionForm');

        $this->from(url(self::PAGE))->patch(self::PAGE, ['address' => 'https://typed.example.org/in'] + $drawn)->assertRedirect(url(self::PAGE));
        $again = $this->get(self::PAGE)->assertOk();

        $this->assertSame(self::DRAWN_TAG, $this->onlyCallTo('PATCH', self::SUBSCRIPTION_PATH)['headers']['If-Match'] ?? null);
        $again->assertSee('Someone changed this since you opened it. Open it again and make your change there.');
        $again->assertSee('name="drawn[address]" value="https://moved.example.org/in"', false)->assertSee('value="https://typed.example.org/in"', false);
        $again->assertSee('<input type="hidden" name="etag" value="'.e(self::DRAWN_TAG).'">', false);
    }

    public function test_a_new_url_shows_its_new_secret_once_on_a_whole_page_kept_nowhere_and_a_reload_shows_it_never_again(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->holding(...self::MANAGES);
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/webhooks');
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->always('GET', self::SUBSCRIPTION_PATH.'/neighbors', 200, self::neighbors('Subscription'));
        $drawn = self::fieldsOf((string) $this->get(self::PAGE.'?'.$kept)->assertOk()->getContent(), 'subscriptionForm');
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 200, ['webhookSubscription' => self::subscription(['address' => 'https://new.example.org/in']), 'signingSecret' => self::SECRET]);
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it.'));
        $input = ['address' => 'https://new.example.org/in'] + $drawn;

        $shown = $this->from(url(self::PAGE).'?'.$kept)->patch(self::PAGE.'?'.$kept, $input);

        $shown->assertOk();
        self::assertAnAdminPage($shown);
        $html = (string) $shown->getContent();
        $this->assertSame(1, substr_count($html, 'value="'.self::SECRET.'"'), 'The secret is drawn once.');
        $this->assertStringContainsString('It has a new signing secret', $html);
        $this->assertStringContainsString('This is the only time the secret is shown. Copy it', $html, 'A reload adds nothing, so the page says nothing of one.');
        $this->assertStringContainsString('href="'.url(self::PAGE).'?'.$kept.'" data-testid="copiedSecret">I have copied it', $html, 'I have copied it keeps where the page was opened from.');
        $this->assertStringNotContainsString('data-mh-modal-body', $html);
        $this->assertSame(['address' => 'https://new.example.org/in'], $this->api->callsTo('PATCH', self::SUBSCRIPTION_PATH)[0]['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()), 'The secret is kept in no session or flash.');
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()), 'Nor in the log.');

        $reload = $this->from(url(self::PAGE).'?'.$kept)->patch(self::PAGE.'?'.$kept, $input);
        $reload->assertRedirect(url(self::PAGE).'?'.$kept);
        $this->assertStringNotContainsString(self::SECRET, (string) $reload->getContent(), 'A reload sends the change again with the tag it was drawn with, which the API refuses.');
        $this->get(self::PAGE)->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_a_reload_of_the_page_that_showed_the_new_secret_says_it_was_already_shown(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $drawn = self::fieldsOf((string) $this->get(self::PAGE)->assertOk()->getContent(), 'subscriptionForm');
        $this->api->answer('GET', self::SUBSCRIPTION_PATH, 200, self::subscription(['etag' => '"r0000000000000000000000000000beef"', 'address' => 'https://new.example.org/in']));
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 412, self::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));

        $this->from(url(self::PAGE))->patch(self::PAGE, ['address' => 'https://new.example.org/in'] + $drawn)
            ->assertRedirect(url(self::PAGE))->assertSessionHas('admin.refusal', ['code' => 'changedSinceRead', 'message' => ChangeWebhookSubscription::SECRET_SHOWN, 'fields' => []]);
    }

    public function test_the_dialog_stands_over_the_page_and_its_answer_sends_the_form_once_shows_the_secret_once_and_keeps_where_the_page_was_opened_from(): void
    {
        $this->holding(...self::MANAGES);
        $from = '/admin/webhooks';
        $page = self::PAGE.'?'.ListAddress::FIELD.'='.rawurlencode($from);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->always('GET', self::SUBSCRIPTION_PATH.'/neighbors', 200, self::neighbors('Subscription'));
        $drawn = self::fieldsOf((string) $this->get($page)->assertOk()->getContent(), 'subscriptionForm');
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 200, ['webhookSubscription' => self::subscription(['address' => 'https://new.example.org/in']), 'signingSecret' => self::SECRET]);

        $this->from(url($page))->patch($page, ['address' => 'https://new.example.org/in'] + $drawn)->assertRedirect(url($page));
        $dialog = app(Reauthentications::class)->dialogFor(self::PAGE);
        $this->assertNotNull($dialog, 'The dialog stands over the subscription\'s page.');
        $this->assertSame(self::PAGE, $dialog->sendTo);
        $again = $this->from(url($page))->patch($dialog->sendTo, [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $again->assertOk();
        $this->assertSame(1, substr_count((string) $again->getContent(), 'value="'.self::SECRET.'"'));
        $again->assertSee('href="'.url($page).'" data-testid="copiedSecret"', false);
        $sent = $this->api->callsTo('PATCH', self::SUBSCRIPTION_PATH);
        $this->assertCount(2, $sent);
        $this->assertSame(['address' => 'https://new.example.org/in'], $sent[1]['body']);
        $this->assertSame(self::DRAWN_TAG, $sent[1]['headers']['If-Match'] ?? null);
        $this->from(url($page))->patch($dialog->sendTo, [Reauthentications::STATE_FIELD => $dialog->state])->assertStatus(409);
        $this->assertCount(2, $this->api->callsTo('PATCH', self::SUBSCRIPTION_PATH), 'The form is sent once.');
    }

    public function test_without_a_permission_each_control_is_drawn_disabled_with_the_kits_words_and_a_form_drawn_disabled_sends_nothing(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription(['carriesPersonalData' => true]));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $head = InPlace::part($html, 'subscriptionHead');
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]*title="'.preg_quote(NoPermission::WORDS, '/').'"[^>]*data-testid="save">Save/', $head);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]*data-testid="removeSubscription"/', $head, 'Remove the webhook is drawn disabled in More.');
        $details = InPlace::part($html, 'subscriptionDetails');
        $this->assertMatchesRegularExpression('/<fieldset\s+disabled(="")?\s+data-testid="subscriptionFields">/', $details);
        $this->assertStringContainsString(NoPermission::WORDS, $details);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]*data-testid="subscriptionDeliveries">See its deliveries/', $details);
        $this->assertSame([], array_diff_key(self::fieldsOf($html, 'subscriptionForm'), ['etag' => true, 'drawn' => true]), 'A form drawn disabled sends no field.');
        $new = (string) $this->get('/admin/webhooks/new')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<fieldset\s+disabled>/', $new);
        $this->assertMatchesRegularExpression('/<button type="button" [^>]*disabled(="")?[^>]*title="'.preg_quote(NoPermission::WORDS, '/').'"[^>]*data-testid="modalSave">Add the webhook/', $new);
        $this->assertStringNotContainsString('data-testid="subscriptionCarriesOffOnly"', $html, 'A person who may not change it is told nothing of turning it off.');

        $this->patch(self::PAGE, ['hooks' => ['person.created']] + self::fieldsOf($html, 'subscriptionForm'))->assertSessionHas(AdminFeedback::DONE, 'Nothing was changed.');
        $this->assertSame([], $this->api->callsTo('PATCH', self::SUBSCRIPTION_PATH), 'A form whose fields were drawn disabled changes nothing.');
    }

    public function test_a_person_known_not_to_hold_the_export_permission_sees_an_unticked_tick_disabled_with_the_kits_words_and_it_is_never_read(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView, PermissionKey::SystemWebhookSubscriptionEdit, PermissionKey::SystemWebhookSubscriptionCreate);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $new = (string) $this->get('/admin/webhooks/new')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<input [^>]*name="carriesPersonalData"[^>]*disabled#', $page);
        $this->assertDoesNotMatchRegularExpression('#<input [^>]*name="address"[^>]*disabled#', $page, 'The other fields stay open.');
        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part($page, 'subscriptionDetails'));
        $this->assertStringNotContainsString('data-testid="subscriptionCarriesOffOnly"', $page);
        $this->assertMatchesRegularExpression('#<input [^>]*name="carriesPersonalData"[^>]*disabled#', $new);
        $this->assertDoesNotMatchRegularExpression('#<input [^>]*name="address"[^>]*disabled#', $new);
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 200, ['webhookSubscription' => self::subscription(['hooks' => ['person.created']])]);
        $this->holding(...self::MANAGES);

        $this->patch(self::PAGE, ['hooks' => ['person.created'], 'carriesPersonalData' => '1'] + self::fieldsOf($page, 'subscriptionForm'));

        $this->assertSame(['hooks' => ['person.created']], $this->onlyCallTo('PATCH', self::SUBSCRIPTION_PATH)['body'], 'A tick drawn disabled is not read: not when ticked by a tampered form, not when the permission came since.');
    }

    public function test_a_person_known_not_to_hold_the_export_permission_can_untick_a_ticked_tick_and_is_told_so(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView, PermissionKey::SystemWebhookSubscriptionEdit, PermissionKey::SystemWebhookDeliveryView);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription(['carriesPersonalData' => true]));

        $page = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $details = InPlace::part($page, 'subscriptionDetails');
        $this->assertMatchesRegularExpression('#<input [^>]*name="carriesPersonalData" value="1" checked(="")? aria-describedby="subscriptionCarriesOffOnly subscriptionCarries-hint">#', $details, 'Drawn ticked, it stays open.');
        $this->assertStringContainsString('<div class="form-hint mb-3" id="subscriptionCarriesOffOnly" data-testid="subscriptionCarriesOffOnly">'.PersonalDataTick::OFF_ONLY.'</div>', $details);
        $this->assertStringNotContainsString(NoPermission::WORDS, $details);
        $this->api->answer('PATCH', self::SUBSCRIPTION_PATH, 200, ['webhookSubscription' => self::subscription(['hooks' => ['person.created']])]);
        $drawn = self::fieldsOf($page, 'subscriptionForm');
        unset($drawn['carriesPersonalData']);

        $this->patch(self::PAGE, ['hooks' => ['person.created']] + $drawn);

        $this->assertSame(['hooks' => ['person.created'], 'carriesPersonalData' => false], $this->onlyCallTo('PATCH', self::SUBSCRIPTION_PATH)['body'], 'Unticked, it is sent off, with the other change.');
    }

    public function test_remove_sends_its_tag_once_and_goes_on_to_where_the_page_was_opened_from_and_never_elsewhere(): void
    {
        $this->holding(...self::MANAGES);
        $trusted = ListAddress::FIELD.'='.rawurlencode('/admin/plugins/PluginId00000000000001');
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $head = InPlace::part((string) $this->get(self::PAGE.'?'.$trusted)->assertOk()->getContent(), 'subscriptionHead');
        $this->assertStringContainsString('action="'.url(self::PAGE).'?'.$trusted.'"', $head, 'Remove keeps where the page was opened from.');
        $this->assertStringContainsString('Nothing more is sent to https://hooks.example.org/in.', $head);
        $this->assertStringContainsString('>Remove it</button>', $head);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="'.preg_quote(url(self::PAGE).'?'.$trusted, '#').'" data-mh-page(="")?>#', $head, 'Remove is sent as a page of its own.');
        $forms = $head.InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'subscriptionDetails').(string) $this->get('/admin/webhooks/new')->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('#<form [^>]*data-mh-target#', $forms, 'No form whose answer may show the secret, nor Remove, names a part.');
        $this->api->answer('DELETE', self::SUBSCRIPTION_PATH, 204);
        $this->api->answer('DELETE', self::SUBSCRIPTION_PATH, 204);
        $this->api->answer('DELETE', self::SUBSCRIPTION_PATH, 404, self::refusal('notFound', 'There is no such subscription.'));

        $this->delete(self::PAGE.'?'.$trusted, ['etag' => self::DRAWN_TAG])
            ->assertRedirect(url('/admin/plugins/PluginId00000000000001'))->assertSessionHas(AdminFeedback::DONE, 'The webhook was removed. Nothing more is sent to its URL.');
        $this->delete(self::PAGE.'?'.ListAddress::FIELD.'='.rawurlencode('https://elsewhere.example/admin/plugins'), ['etag' => self::DRAWN_TAG])->assertRedirect(url('/admin/webhooks'));
        $this->delete(self::PAGE.'?'.$trusted, ['etag' => self::DRAWN_TAG])
            ->assertRedirect(url(self::PAGE).'?'.$trusted)->assertSessionHas('admin.refusal', ['code' => 'notFound', 'message' => 'There is no such subscription.', 'fields' => []]);

        $sent = $this->api->callsTo('DELETE', self::SUBSCRIPTION_PATH);
        $this->assertCount(3, $sent, 'Each press sends one call.');
        $this->assertSame(self::DRAWN_TAG, $sent[0]['headers']['If-Match'] ?? null);
    }

    public function test_new_webhook_opens_in_a_modal_that_posts_to_its_own_address_and_shows_the_secret_once_on_a_whole_page_kept_nowhere(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->holding(...self::MANAGES);
        $this->api->answer('GET', '/api/v1/webhookSubscriptions', 200, ['items' => [], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->answer('POST', '/api/v1/webhookSubscriptions', 201, ['webhookSubscription' => self::subscription(), 'signingSecret' => self::SECRET]);

        $list = (string) $this->get('/admin/webhooks')->assertOk()->getContent();
        $new = (string) $this->get('/admin/webhooks/new')->assertOk()->getContent();
        $made = $this->from(url('/admin/webhooks'))->post('/admin/webhooks/new', ['address' => 'https://hooks.example.org/in', 'hooks' => ['person.created', 'membership.lapsed'], 'carriesPersonalData' => '1']);

        $this->assertMatchesRegularExpression('#href="http://localhost/admin/webhooks/new" data-mh-modal[^>]*data-testid="newSubscription">Add a webhook#', $list, 'Add a webhook opens its form in a modal.');
        $this->assertStringContainsString('data-mh-modal-body', $new);
        $this->assertMatchesRegularExpression('#<form class="mh-modal__form" method="post" action="http://localhost/admin/webhooks/new" data-mh-shown-once data-testid="newSubscriptionForm">#', $new, 'It posts to its own address and is sent as a page.');
        $this->assertStringNotContainsString('name="'.IdempotencyKeys::FIELD.'"', $new, 'A kept answer would keep the secret, so the form sends no key.');
        $this->assertStringContainsString('The signing secret is shown once, on the next page.', $new);
        $made->assertOk();
        self::assertAnAdminPage($made);
        $this->assertSame(1, substr_count((string) $made->getContent(), 'value="'.self::SECRET.'"'));
        $made->assertSee(e(AddWebhookSubscription::AGAIN), false);
        $made->assertSee('href="'.url(self::PAGE).'?'.ListAddress::FIELD.'='.rawurlencode('/admin/webhooks').'" data-testid="copiedSecret"', false);
        $this->assertSame(['address' => 'https://hooks.example.org/in', 'hooks' => ['person.created', 'membership.lapsed'], 'carriesPersonalData' => true], $this->onlyCallTo('POST', '/api/v1/webhookSubscriptions')['body']);
        $this->assertStringNotContainsString(self::SECRET, serialize($this->app['session.store']->all()));
        $this->assertStringNotContainsString(self::SECRET, serialize($log->entries()));
        $this->get('/admin/webhooks/new')->assertOk()->assertDontSee(self::SECRET);
    }

    public function test_a_refused_new_webhook_comes_back_to_its_form_with_what_was_typed_and_its_field_marked(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->answer('POST', '/api/v1/webhookSubscriptions', 422, self::refusal('addressRefused', 'That address cannot be sent to.', ['address' => 'It points inside the network.']));

        $this->from(url('/admin/webhooks'))->post('/admin/webhooks/new', ['address' => 'https://192.0.2.1/in', 'hooks' => ['person.created', 'membership.lapsed'], 'carriesPersonalData' => '1'])
            ->assertRedirect('http://localhost/admin/webhooks/new');
        $page = $this->get('/admin/webhooks/new');

        $page->assertSee('That address cannot be sent to.')->assertSee('It points inside the network.');
        $page->assertSee('class="form-control is-invalid" id="subscriptionAddress" name="address" value="https://192.0.2.1/in"', false);
        $page->assertSee('value="person.created" checked', false)->assertSee('value="membership.lapsed" checked', false)->assertDontSee('value="person.updated" checked', false);
        $page->assertSee('name="carriesPersonalData" value="1" checked', false);
    }

    public function test_new_webhook_meets_the_dialog_over_the_page_it_was_opened_on_and_its_answer_shows_the_secret_once(): void
    {
        $this->holding(...self::MANAGES);
        $this->api->answer('POST', '/api/v1/webhookSubscriptions', 403, self::reauthenticationNeeded());
        $this->reauthenticationAddressAnswered();
        $this->api->answer('POST', '/api/v1/webhookSubscriptions', 201, ['webhookSubscription' => self::subscription(), 'signingSecret' => self::SECRET]);

        $this->from(url('/admin/webhooks'))->post('/admin/webhooks/new', ['address' => 'https://hooks.example.org/in', 'hooks' => ['person.created']])->assertRedirect('/admin/webhooks');
        $dialog = app(Reauthentications::class)->dialogFor('/admin/webhooks');
        $this->assertNotNull($dialog, 'The dialog stands over the list the modal was opened on.');
        $this->assertSame('/admin/webhooks/new', $dialog->sendTo, 'Its answer is sent to the form\'s own address, which opens as a page.');
        $made = $this->from(url('/admin/webhooks'))->post($dialog->sendTo, [Reauthentications::STATE_FIELD => $dialog->state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456']);

        $made->assertOk();
        $this->assertSame(1, substr_count((string) $made->getContent(), 'value="'.self::SECRET.'"'));
        $sent = $this->api->callsTo('POST', '/api/v1/webhookSubscriptions');
        $this->assertCount(2, $sent);
        $this->assertSame(['address' => 'https://hooks.example.org/in', 'hooks' => ['person.created'], 'carriesPersonalData' => false], $sent[1]['body']);
    }

    public function test_a_delivery_steps_through_the_log_as_filtered_within_its_subscription_and_resend_keeps_where_it_was_opened_from(): void
    {
        $this->holding(PermissionKey::SystemWebhookSubscriptionView, PermissionKey::SystemWebhookDeliveryView, PermissionKey::SystemWebhookDeliveryReplay);
        $this->api->always('GET', self::SUBSCRIPTION_PATH, 200, self::subscription());
        $this->api->always('GET', '/api/v1/webhookDeliveries', 200, ['items' => [self::delivery()], 'previousCursor' => null, 'nextCursor' => null]);
        $this->api->always('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID, 200, self::delivery());
        $this->api->answer('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/neighbors', 200, self::neighbors('Delivery'));

        $subscription = (string) $this->get(self::PAGE)->assertOk()->getContent();
        preg_match('#href="([^"]*)" data-testid="subscriptionDeliveries"#', $subscription, $log);
        $list = (string) $this->get(html_entity_decode($log[1] ?? '').'&state=failed')->assertOk()->getContent();
        preg_match('#href="(http://localhost/admin/webhookDeliveries/'.self::DELIVERY_ID.'\?'.ListAddress::FIELD.'=[^"]+)"#', $list, $row);
        $this->assertArrayHasKey(1, $row, 'The log\'s row leads to the delivery\'s page with the log\'s address.');
        $address = html_entity_decode($row[1] ?? '');
        $html = (string) $this->get($address)->assertOk()->getContent();

        $query = $this->api->callsTo('GET', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/neighbors')[0]['query'];
        ksort($query);
        $this->assertSame(['state' => 'failed', 'webhookSubscriptionId' => self::SUBSCRIPTION_ID], $query, 'The neighbors are read within the subscription, under the log\'s filters.');
        $head = InPlace::part($html, 'deliveryHead');
        $kept = substr($address, strpos($address, '?') + 1);
        $this->assertStringContainsString('href="'.url('/admin/webhookDeliveries/'.str_pad('DeliveryNewer', 22, '0')).'?'.e($kept).'" rel="prev"', $head);
        $this->assertStringContainsString('2 of 3', $head);
        $this->assertStringContainsString('action="'.url('/admin/webhookDeliveries/'.self::DELIVERY_ID.'/replays').'?'.e($kept).'"', $head, 'Resend keeps where the page was opened from.');
        $this->assertStringNotContainsString('data-testid="more"', $head, 'A delivery has no other act.');
        $this->assertMatchesRegularExpression('#<a [^>]*href="\#deliveryAttempts"#', $head);
        $this->assertMatchesRegularExpression('#<a [^>]*href="\#deliverySent"#', $head);
        $this->api->answer('POST', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/replay', 202, self::delivery(['state' => 'waiting']));

        $this->post('/admin/webhookDeliveries/'.self::DELIVERY_ID.'/replays?'.$kept)->assertRedirect(url('/admin/webhookDeliveries/'.self::DELIVERY_ID).'?'.$kept);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/webhookDeliveries/'.self::DELIVERY_ID.'/replay'));
    }

    public function test_an_incoming_webhook_steps_through_the_log_as_filtered_with_retry_where_save_would_stand_and_give_it_up_in_more(): void
    {
        $this->holding(PermissionKey::SystemIncomingWebhookView, PermissionKey::SystemIncomingWebhookReplay);
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/incomingWebhooks?state=failed&pluginId=PluginId00000000000001');
        $this->api->answer('GET', '/api/v1/incomingWebhooks', 200, ['items' => [self::incoming()], 'previousCursor' => null, 'nextCursor' => null, 'waitingForSender' => 0, 'waitingForSenderSince' => null]);
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming(['state' => 'failed', 'body' => '{}', 'proven' => true, 'mayBeGivenUp' => true]));
        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/neighbors', 200, self::neighbors('Incoming'));

        $list = (string) $this->get('/admin/incomingWebhooks?state=failed&pluginId=PluginId00000000000001')->assertOk()->getContent();
        $html = (string) $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID.'?'.$kept)->assertOk()->getContent();

        $this->assertStringContainsString('href="'.url('/admin/incomingWebhooks/'.self::INCOMING_ID).'?'.ListAddress::FIELD.'=', $list, 'A row leads to the message\'s page with the log\'s address.');
        $query = $this->api->callsTo('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/neighbors')[0]['query'];
        ksort($query);
        $this->assertSame(['pluginId' => 'PluginId00000000000001', 'state' => 'failed'], $query);
        $head = InPlace::part($html, 'incomingHead');
        $this->assertStringContainsString('href="'.url('/admin/incomingWebhooks/'.str_pad('IncomingOlder', 22, '0')).'?'.$kept.'" rel="next"', $head);
        $this->assertMatchesRegularExpression('#data-testid="more".*<summary class="dropdown-item text-danger">Give it up</summary>.*action="'.preg_quote(url('/admin/incomingWebhooks/'.self::INCOMING_ID.'/refusals').'?'.$kept, '#').'".*</details>\s*</div>\s*</details>\s*<form method="post" action="'.preg_quote(url('/admin/incomingWebhooks/'.self::INCOMING_ID.'/replays').'?'.$kept, '#').'"[^>]*data-testid="replayForm">.*>Retry</button>#s', $head, 'Give it up stands in More, Retry after it where Save would, each keeping where the page was opened from.');
        $this->api->answer('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/refuse', 200, self::incoming(['state' => 'refused']));
        $this->api->answer('POST', '/api/v1/incomingWebhooks/'.self::INCOMING_ID.'/replay', 202, self::incoming(['state' => 'waiting']));
        $this->post('/admin/incomingWebhooks/'.self::INCOMING_ID.'/refusals?'.$kept)->assertRedirect(url('/admin/incomingWebhooks/'.self::INCOMING_ID).'?'.$kept);
        $this->post('/admin/incomingWebhooks/'.self::INCOMING_ID.'/replays?'.$kept)->assertRedirect(url('/admin/incomingWebhooks/'.self::INCOMING_ID).'?'.$kept);

        $this->api->answer('GET', '/api/v1/incomingWebhooks/'.self::INCOMING_ID, 200, self::incoming());
        $neither = InPlace::part((string) $this->get('/admin/incomingWebhooks/'.self::INCOMING_ID)->assertOk()->getContent(), 'incomingHead');
        $this->assertStringNotContainsString('replayForm', $neither, 'Nothing kept: no Retry.');
        $this->assertStringNotContainsString('data-testid="more"', $neither, 'Not to be given up: no More.');
    }

    /**
     * What a form of the page sends as it is drawn, as a browser sends it: each field that is not disabled, a box
     * only where it is ticked.
     *
     * @param  string  $html  The page.
     * @param  string  $testid  The form's `data-testid`.
     * @return array<string, mixed>
     */
    private static function fieldsOf(string $html, string $testid): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="'.$testid.'"]');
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
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }

    /**
     * Assert that texts stand in a page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $texts  The texts.
     */
    private function assertSeeInOrderOf(string $html, array $texts): void
    {
        $at = 0;
        foreach ($texts as $text) {
            $here = strpos($html, $text, $at);
            $this->assertNotFalse($here, 'The page draws, in order: '.$text);
            $at = $here + strlen($text);
        }
    }
}
