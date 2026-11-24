<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\PaymentSettings\ShowPaymentSettings;
use App\Http\Middleware\AnswerModal;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The Payment settings page (docs/design.md ADM-18, PAY-4, PAY-10), with the client faked: the matrix
 * with a row for each payment plugin that is on and its three columns, each press of a switch sending the
 * matrix whole with its one change under the tag it was drawn with, in place; the Priority of each Yes in
 * a customer column of more than one, whose change sends that column in its new order, and the one Save
 * drawn for a browser without script, which refuses a column whose numbers give no one order; a yes the
 * server says cannot be given drawn disabled with its reason; the lines for a column with no yes and for
 * no plugin on; the link to the People list's filter; the refunds of imported payments, each source's
 * Save sending its own entry; every control drawn disabled without the permission to change settings;
 * and each refusal the server can give for the settings drawn in place in its words, a tag that no
 * longer matches with the card drawn from a fresh read.
 */
final class PaymentSettingsScreenTest extends AdminScreenTestCase
{
    /** An admin who may change the payment settings. */
    private const array MANAGER = ['system.setting.view', 'system.setting.delete', 'system.setting.edit', 'members.person.identify', 'members.personList.view', 'system.pluginFault.view', 'system.pluginSetting.view', 'system.plugin.view'];

    /** The page. */
    private const string PAGE = 'http://localhost/admin/paymentSettings';

    /** The matrix's tag, as the read gives it. */
    private const string USES_TAG = '"r0a1b2c3d4e5f60718293a4b5c6d7e8f9"';

    /** The refunds setting's tag, as the read gives it. */
    private const string REFUNDS_TAG = '"r1b2c3d4e5f60718293a4b5c6d7e8f90a"';

    public function test_the_page_draws_a_row_for_each_plugin_with_its_status_and_five_columns_and_each_yes_its_priority(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings(
            [self::plugin('first', 'First Pay', [true, true, false]), self::plugin('second', 'Second Pay', [true, false, true], fits: false, unfitReason: 'Built for an older version.')],
            ['recurringCharges' => [A::id('first'), A::id('second')], 'singlePayments' => [A::id('first')], 'adminCharges' => [A::id('second')]],
        ));

        $page = $this->get('/admin/paymentSettings');

        self::assertAdminPage($page);
        self::assertMenuEntryIn($page, 'Payment settings', 'Financials');
        $page->assertSee('Which payment company is used for what. A renewal is charged where the member\'s payment method is saved, and a refund goes back through the company that took the payment.', false);
        $page->assertSeeInOrder(['Name', 'Status', 'Membership dues and recurring charges', 'Single payments', 'An admin may charge to it']);
        $page->assertSeeInOrder(['First Pay', 'On', 'Yes', 'Priority', 'Yes', 'No', 'Second Pay', 'Built for an older version.', 'Yes', 'Priority', 'No', 'Yes']);
        $html = (string) $page->getContent();
        $this->assertSame(2, substr_count($html, 'data-testid="paymentPlugin"'));
        $this->assertSame(['1', '2'], self::priorities($html, 'recurringCharges'), 'Each yes of the column of two has its priority, as the order stands.');
        $this->assertSame([], self::priorities($html, 'singlePayments'), 'A column with one yes shows no priority.');
        $this->assertSame([], self::priorities($html, 'adminCharges'), 'The admin column keeps no order.');
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $select = $document->getElementById('priority-recurringCharges-'.A::id('second'));
        $this->assertInstanceOf(Element::class, $select);
        $this->assertSame(['1', '2'], array_map(static fn (Element $option): string => (string) $option->getAttribute('value'), iterator_to_array($select->querySelectorAll('option'))));
        $label = $document->querySelector('label[for="priority-recurringCharges-'.A::id('second').'"]');
        $this->assertInstanceOf(Element::class, $label);
        $this->assertSame('Priority, Membership dues and recurring charges, for Second Pay', self::spoken($label->textContent), 'A screen reader hears the plugin and the column.');
        $page->assertSee('Priority 1 is shown first and already chosen at checkout.');
        $this->assertStringNotContainsString('Move up', $html);
        $this->assertStringNotContainsString('Move down', $html);
        $this->assertStringNotContainsString('data-testid="noneOffered"', $html);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/paymentSettings'));
    }

    public function test_a_switch_sends_the_whole_matrix_with_its_one_change_under_its_tag_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [A::id('first')], 'singlePayments' => [], 'adminCharges' => [A::id('first')]];
        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', [...$matrix, 'singlePayments' => [A::id('first')]]));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [true, true, true])], [...$matrix, 'singlePayments' => [A::id('first')]]));

        $this->call('POST', '/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($matrix), 'use' => 'singlePayments', 'pluginId' => A::id('first'), 'change' => 'yes'], [], [], InPlace::pressed(ShowPaymentSettings::USES, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowPaymentSettings::USES))->assertOk()->getContent();

        $sent = $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses');
        $this->assertCount(1, $sent);
        $this->assertSame(['value' => ['recurringCharges' => [A::id('first')], 'singlePayments' => [A::id('first')], 'adminCharges' => [A::id('first')]]], self::body($sent[0]));
        $this->assertSame(self::USES_TAG, $sent[0]['headers']['If-Match']);
        $card = InPlace::part($html, ShowPaymentSettings::USES);
        $this->assertSame(3, substr_count($card, 'aria-checked="true"'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The payment settings are saved.</div>', $html);

        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', $matrix));
        $this->post('/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($matrix), 'use' => 'adminCharges', 'pluginId' => A::id('first'), 'change' => 'no'])->assertRedirect(self::PAGE);
        $this->assertSame(['value' => ['recurringCharges' => [A::id('first')], 'singlePayments' => [], 'adminCharges' => []]], self::body($this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses')[1]), 'No takes the plugin out of that column alone.');
    }

    public function test_a_yes_the_server_says_cannot_be_given_is_drawn_disabled_with_its_reason(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings(
            [self::plugin('first', 'First Pay', [false, false, true], reasons: ['Can\'t take payments at checkout.', 'Can\'t take payments at checkout.', null])],
            ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => [A::id('first')]],
        ));

        $html = (string) $this->get('/admin/paymentSettings')->assertOk()->getContent();

        $this->assertSame(2, (int) preg_match_all('/<button type="button" class="btn btn-sm btn-outline-secondary" disabled(="")? title="Can\'t take payments at checkout\." data-testid="useSwitch">No/', $html));
        $this->assertSame(2, substr_count($html, 'data-testid="useReason">Can\'t take payments at checkout.</div>'));
        $this->assertSame(1, substr_count($html, 'role="switch"'), 'The admin column can still be switched.');
    }

    public function test_a_change_of_a_priority_sends_the_column_in_its_new_order_under_its_tag_and_redraws_the_card_in_place(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [A::id('first'), A::id('second'), A::id('third')], 'singlePayments' => [A::id('second'), A::id('first')], 'adminCharges' => [A::id('first')]];
        $plugins = [self::plugin('first', 'First Pay', [true, true, true]), self::plugin('second', 'Second Pay', [true, true, false]), self::plugin('third', 'Third Pay', [true, false, false])];
        $after = [...$matrix, 'recurringCharges' => [A::id('third'), A::id('first'), A::id('second')]];
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings($plugins, $matrix));
        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', $after));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings($plugins, $after));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $form = self::prioritiesForm($html, ['recurringCharges' => [A::id('third') => '1']]);
        $this->call('POST', $form['action'], $form['fields'], [], [], InPlace::pressed(ShowPaymentSettings::USES, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $redrawn = (string) $this->get(self::PAGE, InPlace::read(ShowPaymentSettings::USES))->assertOk()->getContent();

        $sent = $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses');
        $this->assertCount(1, $sent);
        $this->assertSame(['value' => $after], self::body($sent[0]), 'The plugin takes the place chosen, the others keep their order around it, and the other columns are sent as they were.');
        $this->assertSame(self::USES_TAG, $sent[0]['headers']['If-Match']);
        $card = InPlace::part($redrawn, ShowPaymentSettings::USES);
        $this->assertSame(['2', '3', '1'], self::priorities($card, 'recurringCharges'), 'The card is drawn with the numbers as they now stand, the rows in the server\'s order.');
        $this->assertStringContainsString('data-mh-notice data-testid="done">The payment settings are saved.</div>', $redrawn);
    }

    public function test_a_priority_moved_down_the_column_lets_the_others_keep_their_order(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [A::id('first'), A::id('second'), A::id('third')], 'singlePayments' => [], 'adminCharges' => []];
        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', $matrix));

        $this->post('/admin/paymentSettings/priorities', ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($matrix), 'priorities' => ['recurringCharges' => [A::id('first') => '3', A::id('second') => '2', A::id('third') => '3']]])
            ->assertRedirect(self::PAGE);

        $this->assertSame([A::id('second'), A::id('third'), A::id('first')], self::body($this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses')[0])['value']['recurringCharges']);
    }

    public function test_without_script_the_one_save_sends_every_column_as_chosen_and_refuses_a_number_used_twice(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [A::id('first'), A::id('second'), A::id('third')], 'singlePayments' => [A::id('first'), A::id('second')], 'adminCharges' => []];
        $plugins = [self::plugin('first', 'First Pay', [true, true, false]), self::plugin('second', 'Second Pay', [true, true, false]), self::plugin('third', 'Third Pay', [true, false, false])];
        $this->api->fallback('GET', '/api/v1/paymentSettings', 200, self::settings($plugins, $matrix));
        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', $matrix));
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="savePriorities"'), 'One Save for the whole table.');
        $this->assertMatchesRegularExpression('#<noscript>\s*<div class="mt-3">\s*<button type="submit" class="btn btn-primary" data-testid="savePriorities">#', $html, 'The Save is drawn only without script.');

        $chosen = self::prioritiesForm($html, ['recurringCharges' => [A::id('first') => '3', A::id('third') => '1'], 'singlePayments' => [A::id('first') => '2', A::id('second') => '1']]);
        $this->post($chosen['action'], $chosen['fields'])->assertRedirect(self::PAGE);

        $sent = $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses');
        $this->assertCount(1, $sent);
        $this->assertSame(['value' => ['recurringCharges' => [A::id('third'), A::id('second'), A::id('first')], 'singlePayments' => [A::id('second'), A::id('first')], 'adminCharges' => []]], self::body($sent[0]));
        $this->assertSame(self::USES_TAG, $sent[0]['headers']['If-Match']);

        $twice = self::prioritiesForm($html, ['recurringCharges' => [A::id('first') => '2', A::id('third') => '2']]);
        $this->post($twice['action'], $twice['fields'])->assertRedirect(self::PAGE);

        $this->assertCount(1, $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses'), 'Nothing is saved.');
        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowPaymentSettings::USES);
        $faults = HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR)->querySelectorAll('[data-testid="priorityFault"]');
        $this->assertCount(3, $faults, 'The words stand at each number of that column alone.');
        foreach ($faults as $fault) {
            $this->assertSame('Each priority is used once.', self::spoken($fault->textContent));
            $this->assertStringStartsWith('priority-recurringCharges-', (string) $fault->getAttribute('id'));
        }
        $this->assertStringContainsString('Nothing was saved.', $card);
    }

    public function test_the_old_moves_are_gone(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [A::id('first'), A::id('second')], 'singlePayments' => [], 'adminCharges' => []];
        $this->api->fallback('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [true, false, false]), self::plugin('second', 'Second Pay', [true, false, false])], $matrix));

        foreach (['up', 'down'] as $change) {
            $this->post('/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($matrix), 'use' => 'recurringCharges', 'pluginId' => A::id('second'), 'change' => $change])->assertRedirect(self::PAGE);
        }

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses'));
    }

    public function test_a_column_with_no_yes_says_nobody_can_pay_there_and_no_plugin_on_says_to_enable_one(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [false, true, false])], ['recurringCharges' => [], 'singlePayments' => [A::id('first')], 'adminCharges' => []]));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [true, false, false])], ['recurringCharges' => [A::id('first')], 'singlePayments' => [], 'adminCharges' => []]));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([], ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []]));

        $this->get('/admin/paymentSettings')->assertSee('No company is offered for membership dues and other recurring charges. Nobody can pay those at checkout until one is.')
            ->assertDontSee('No company is offered for single payments.');
        $this->get('/admin/paymentSettings')->assertSee('No company is offered for single payments. Nobody can pay those at checkout until one is.')
            ->assertDontSee('No company is offered for membership dues');
        $none = $this->get('/admin/paymentSettings');

        $none->assertSee('No payment plugin is on. Enable one on the Plugins page first.')->assertSee('href="http://localhost/admin/plugins" data-testid="pluginsLink"', false);
        $none->assertDontSee('data-testid="paymentPlugin"', false);
    }

    public function test_the_card_links_the_people_whose_saved_method_is_at_a_company_not_offered(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [true, true, false])], ['recurringCharges' => [A::id('first')], 'singlePayments' => [A::id('first')], 'adminCharges' => []]));

        $this->get('/admin/paymentSettings')
            ->assertSee('<a href="http://localhost/admin/people?savedMethod=notOfferedAtCheckout" data-testid="notOfferedPeople">People with a saved payment method at a company not offered here</a>', false);
    }

    public function test_a_source_offers_not_refunded_here_and_each_plugin_one_that_cannot_be_chosen_disabled_and_save_sends_its_entry(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([], ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []], [
            self::source('Old Books', null, [self::choice('first', 'First Pay', null), self::choice('second', 'Second Pay', 'Off. Enable it on its page first.')]),
            self::source('Other Books', A::id('first'), [self::choice('first', 'First Pay', null), self::choice('third', 'Third Pay', 'Can\'t refund charges made elsewhere.')]),
        ]));
        $this->api->answer('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin', 200, self::setting('paymentReportsImportedPaymentsPlugin', ['Old Books' => A::id('first')], keyed: true));
        $this->api->answer('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin', 200, self::setting('paymentReportsImportedPaymentsPlugin', [], keyed: true));

        $page = $this->get('/admin/paymentSettings');

        $page->assertSeeInOrder(['Refunds of imported payments', 'Old Books\'s payments are refunded through', 'Not refunded here', 'First Pay', 'Second Pay (Off. Enable it on its page first.)', 'Other Books\'s payments are refunded through']);
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<option value="'.A::id('second').'"\s+disabled>Second Pay \(Off\. Enable it on its page first\.\)</option>#', $html);
        $this->assertMatchesRegularExpression('#<option value="'.A::id('third').'"\s+disabled>Third Pay \(Can&\#039;t refund charges made elsewhere\.\)</option>#', $html);
        $this->assertMatchesRegularExpression('#<option value="'.A::id('first').'" selected\s*>First Pay</option>#', $html, 'The plugin the source names now is chosen.');

        $this->call('POST', '/admin/paymentSettings/importedPayments', ['etag' => self::REFUNDS_TAG, 'source' => 'Old Books', 'pluginId' => A::id('first')], [], [], InPlace::pressed(ShowPaymentSettings::REFUNDS, self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::PAGE);
        $this->post('/admin/paymentSettings/importedPayments', ['etag' => self::REFUNDS_TAG, 'source' => 'Other Books', 'pluginId' => ''])->assertRedirect(self::PAGE);

        $sent = $this->api->callsTo('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin');
        $this->assertSame(['patch' => ['Old Books' => A::id('first')]], self::body($sent[0]));
        $this->assertSame(self::REFUNDS_TAG, $sent[0]['headers']['If-Match']);
        $this->assertSame(['patch' => ['Other Books' => null]], self::body($sent[1]), 'Not refunded here takes the source\'s entry out.');
        $this->assertSame('Other Books\'s payments are not refunded here.', session('admin.done'));
    }

    public function test_no_import_source_says_so(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([], ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []]));

        $this->get('/admin/paymentSettings')->assertSee('No import source is installed.');
    }

    public function test_without_the_permission_to_change_settings_every_control_is_drawn_disabled(): void
    {
        $script = function (): void {
            $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings(
                [self::plugin('first', 'First Pay', [true, true, false]), self::plugin('second', 'Second Pay', [true, true, false])],
                ['recurringCharges' => [A::id('first'), A::id('second')], 'singlePayments' => [A::id('first'), A::id('second')], 'adminCharges' => []],
                [self::source('Old Books', null, [self::choice('first', 'First Pay', null)])],
            ));
        };
        $this->signInHolding(['system.setting.view']);
        $script();

        $html = (string) $this->get('/admin/paymentSettings')->assertOk()->getContent();

        self::assertMenuEntryIn($this->get('/admin/paymentSettings'), 'Payment settings', 'Financials');
        foreach (['useSwitch', 'priority', 'savePriorities', 'refundsPlugin', 'saveRefunds'] as $control) {
            InPlace::assertDisabledIn(InPlace::part($html, in_array($control, ['refundsPlugin', 'saveRefunds'], true) ? ShowPaymentSettings::REFUNDS : ShowPaymentSettings::USES), $control, ShowPaymentSettings::NO_PERMISSION);
        }
        $this->assertStringNotContainsString('for="refunds', $html, 'No label names the select where none is drawn.');
        $this->assertStringNotContainsString('for="priority-', $html, 'No label names a priority where none is drawn.');
        $this->assertStringNotContainsString('<select', InPlace::part($html, ShowPaymentSettings::USES), 'No priority can be chosen.');
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $control = $document->querySelector('#importedRefunds [data-testid="refundsPlugin"]');
        $this->assertInstanceOf(Element::class, $control);
        $this->assertSame('Not refunded here, You need the permission to change settings.', self::spoken($control->textContent), 'Its name says the current choice and why it cannot be changed.');
        $description = $document->getElementById((string) $control->getAttribute('aria-describedby'));
        $this->assertInstanceOf(Element::class, $description);
        $this->assertSame('Old Books\'s payments are refunded through', self::spoken($description->textContent), 'Its description names the source.');
        foreach (InPlace::parts($html, ShowPaymentSettings::USES.' '.ShowPaymentSettings::REFUNDS) as $part) {
            $this->assertStringNotContainsString('type="submit"', $part, 'Nothing can be sent.');
        }
        $this->assertControlsDisabledNotLeftOut('/admin/paymentSettings', [PermissionKey::SystemSettingView], $script);
    }

    public function test_a_value_the_server_refuses_is_drawn_in_the_card_in_its_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []];
        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 400, A::refusal('malformed', 'Some of what was sent is not right.', ['value' => 'Only a payment plugin that takes payments at checkout can be offered to customers.']));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [false, false, false])], $matrix));

        $this->call('POST', '/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($matrix), 'use' => 'singlePayments', 'pluginId' => A::id('first'), 'change' => 'yes'], [], [], InPlace::pressed(ShowPaymentSettings::USES, self::PAGE))
            ->assertRedirect(self::PAGE);
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPaymentSettings::USES))->assertOk()->getContent(), ShowPaymentSettings::USES);

        $this->assertMatchesRegularExpression('#data-testid="refusal".*Some of what was sent is not right\..*Only a payment plugin that takes payments at checkout can be offered to customers\..*data-testid="paymentPlugin"#s', $card, 'The refusal stands in the card, above the table.');
    }

    public function test_a_tag_that_no_longer_matches_draws_the_servers_words_over_the_card_as_it_now_stands(): void
    {
        $this->signInHolding(self::MANAGER);
        $old = ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []];
        $now = ['recurringCharges' => [A::id('first')], 'singlePayments' => [], 'adminCharges' => []];
        $this->api->answer('PUT', '/api/v1/settings/paymentsPluginUses', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [true, false, false])], $now, usesTag: '"r9f8e7d6c5b4a39281706f5e4d3c2b1a0"'));
        $this->api->answer('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin', 412, A::refusal('changedSinceRead', 'Someone changed this since you opened it. Open it again and make your change there.'));
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([], $now, [self::source('Old Books', A::id('first'), [self::choice('first', 'First Pay', null)])]));

        $this->call('POST', '/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($old), 'use' => 'recurringCharges', 'pluginId' => A::id('first'), 'change' => 'yes'], [], [], InPlace::pressed(ShowPaymentSettings::USES, self::PAGE))
            ->assertRedirect(self::PAGE);
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPaymentSettings::USES))->assertOk()->getContent(), ShowPaymentSettings::USES);

        $this->assertMatchesRegularExpression('#data-code="changedSinceRead".*Someone changed this since you opened it\..*data-testid="paymentPlugin"#s', $card);
        $this->assertStringContainsString('aria-checked="true"', $card, 'The card is drawn as the setting now stands.');
        $this->assertStringContainsString('value="&quot;r9f8e7d6c5b4a39281706f5e4d3c2b1a0&quot;"', $card, 'Its forms carry the tag as it now stands.');
        $this->assertStringNotContainsString(htmlspecialchars(self::USES_TAG), $card);

        $this->call('POST', '/admin/paymentSettings/importedPayments', ['etag' => self::REFUNDS_TAG, 'source' => 'Old Books', 'pluginId' => ''], [], [], InPlace::pressed(ShowPaymentSettings::REFUNDS, self::PAGE))
            ->assertRedirect(self::PAGE);
        $refunds = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPaymentSettings::REFUNDS))->assertOk()->getContent(), ShowPaymentSettings::REFUNDS);

        $this->assertMatchesRegularExpression('#data-code="changedSinceRead".*Old Books\'s payments are refunded through.*<option value="'.A::id('first').'" selected="">#s', $refunds, 'The refusal stands beside its source, over the row as it now stands.');
    }

    public function test_each_press_of_the_matrix_sends_the_fields_the_card_drew_and_changes_that_one_cell(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [A::id('first'), A::id('second')], 'singlePayments' => [A::id('first')], 'adminCharges' => [A::id('second')]];
        $this->api->fallback('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [true, true, false]), self::plugin('second', 'Second Pay', [true, false, true])], $matrix));
        $this->api->fallback('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', $matrix));
        $html = (string) $this->get('/admin/paymentSettings')->assertOk()->getContent();
        $presses = [
            'No, Single payments, for Second Pay' => [...$matrix, 'singlePayments' => [A::id('first'), A::id('second')]],
            'Yes, Membership dues and recurring charges, for First Pay' => [...$matrix, 'recurringCharges' => [A::id('second')]],
        ];

        foreach ($presses as $words => $expected) {
            $form = self::drawnForm($html, $words);
            $this->post($form['action'], $form['fields'])->assertRedirect(self::PAGE);

            $sent = $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses');
            $this->assertSame(['value' => $expected], self::body($sent[count($sent) - 1]), $words.' sends the matrix as read with that one change.');
            $this->assertSame(self::USES_TAG, $sent[count($sent) - 1]['headers']['If-Match']);
        }
        $this->assertCount(2, $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses'));
    }

    public function test_a_save_of_a_source_sends_the_fields_its_row_drew(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->answer('GET', '/api/v1/paymentSettings', 200, self::settings([], ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []], [
            self::source('Old Books', null, [self::choice('first', 'First Pay', null)]),
            self::source('Other Books', A::id('first'), [self::choice('first', 'First Pay', null)]),
        ]));
        $this->api->answer('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin', 200, self::setting('paymentReportsImportedPaymentsPlugin', ['Other Books' => A::id('first')], keyed: true));

        $form = self::drawnForm((string) $this->get('/admin/paymentSettings')->assertOk()->getContent(), 'Save, Other Books');
        $this->post($form['action'], $form['fields'])->assertRedirect(self::PAGE);

        $sent = $this->api->callsTo('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin');
        $this->assertCount(1, $sent);
        $this->assertSame(['patch' => ['Other Books' => A::id('first')]], self::body($sent[0]), 'The row sends its own source and the choice it drew.');
        $this->assertSame(self::REFUNDS_TAG, $sent[0]['headers']['If-Match']);
    }

    public function test_a_source_the_server_refuses_is_drawn_beside_that_sources_row_in_its_words(): void
    {
        $this->signInHolding(self::MANAGER);
        $sources = [self::source('Old Books', null, [self::choice('first', 'First Pay', null)]), self::source('Other Books', null, [self::choice('first', 'First Pay', null)])];
        $this->api->fallback('GET', '/api/v1/paymentSettings', 200, self::settings([], ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []], $sources));
        $this->api->answer('PATCH', '/api/v1/settings/paymentReportsImportedPaymentsPlugin', 400, A::refusal('malformed', 'Some of what was sent is not right.', ['patch' => 'First Pay can\'t refund charges made elsewhere.']));

        $this->call('POST', '/admin/paymentSettings/importedPayments', ['etag' => self::REFUNDS_TAG, 'source' => 'Other Books', 'pluginId' => A::id('first')], [], [], InPlace::pressed(ShowPaymentSettings::REFUNDS, self::PAGE))
            ->assertRedirect(self::PAGE);
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowPaymentSettings::REFUNDS))->assertOk()->getContent(), ShowPaymentSettings::REFUNDS);

        $rows = HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR)->querySelectorAll('[data-testid="importSource"]');
        $this->assertCount(2, $rows);
        $this->assertNull($rows[0]->querySelector('[data-testid="refusal"]'), 'The other source\'s row draws no refusal.');
        $refusal = $rows[1]->querySelector('[data-testid="refusal"]');
        $this->assertInstanceOf(Element::class, $refusal);
        $this->assertStringContainsString('Some of what was sent is not right.', self::spoken($refusal->textContent));
        $this->assertStringContainsString('First Pay can\'t refund charges made elsewhere.', self::spoken($refusal->textContent));
    }

    public function test_a_press_whose_form_does_not_say_what_it_changes_sends_nothing(): void
    {
        $this->signInHolding(self::MANAGER);
        $this->api->fallback('GET', '/api/v1/paymentSettings', 200, self::settings([self::plugin('first', 'First Pay', [false, false, false])], ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []]));

        $this->post('/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => 'not a matrix', 'use' => 'singlePayments', 'pluginId' => A::id('first'), 'change' => 'yes'])->assertRedirect(self::PAGE);
        $this->post('/admin/paymentSettings/uses', ['etag' => self::USES_TAG, 'matrix' => '{}', 'use' => 'singlePayments', 'pluginId' => A::id('first'), 'change' => 'sideways'])->assertRedirect(self::PAGE);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/settings/paymentsPluginUses'));
        $this->get(self::PAGE)->assertSee('Nothing was saved. Open the page again, then press the switch.');
    }

    public function test_a_save_the_server_asks_a_reauthentication_of_is_sent_again_after_it(): void
    {
        $this->signInHolding(self::MANAGER);
        $matrix = ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => []];

        $again = $this->sendThroughReauthentication('PUT', '/api/v1/settings/paymentsPluginUses', 200, self::setting('paymentsPluginUses', [...$matrix, 'adminCharges' => [A::id('first')]]), '/admin/paymentSettings', 'POST', '/admin/paymentSettings/uses',
            ['etag' => self::USES_TAG, 'matrix' => (string) json_encode($matrix), 'use' => 'adminCharges', 'pluginId' => A::id('first'), 'change' => 'yes'], 'setSetting', ['settingKey' => 'paymentsPluginUses']);

        $again->assertRedirect(self::PAGE);
        $this->assertSame('The payment settings are saved.', session('admin.done'));
    }

    /**
     * Text as a screen reader reads it: its runs of white space as one space.
     *
     * @param  ?string  $text  The text.
     */
    private static function spoken(?string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $text));
    }

    /**
     * The form of the button a page draws with these words, as the browser would send it: its address and
     * each of its fields with the value drawn, a select's being the option drawn chosen.
     *
     * @param  string  $html  The page.
     * @param  string  $words  The button's words, as a screen reader reads them.
     * @return array{action: string, fields: array<string, string>}
     */
    private static function drawnForm(string $html, string $words): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $found = [];
        foreach ($document->querySelectorAll('form button[type="submit"]') as $button) {
            if (self::spoken($button->textContent) === $words) {
                $found[] = $button->closest('form');
            }
        }
        self::assertCount(1, $found, 'The page draws one button that says: '.$words);
        $form = $found[0];
        self::assertInstanceOf(Element::class, $form);
        $fields = [];
        foreach ($form->querySelectorAll('input[name]') as $input) {
            $fields[(string) $input->getAttribute('name')] = (string) $input->getAttribute('value');
        }
        foreach ($form->querySelectorAll('select[name]') as $select) {
            $chosen = $select->querySelector('option[selected]');
            $fields[(string) $select->getAttribute('name')] = (string) $chosen?->getAttribute('value');
        }

        return ['action' => (string) $form->getAttribute('action'), 'fields' => $fields];
    }

    /**
     * The numbers a page draws chosen for each Yes of a column, in the order of the rows.
     *
     * @param  string  $html  The page, or a part of it.
     * @param  string  $use  The column.
     * @return list<string>
     */
    private static function priorities(string $html, string $use): array
    {
        $chosen = [];
        foreach (HTMLDocument::createFromString('<!doctype html><body>'.$html, LIBXML_NOERROR)->querySelectorAll('select[data-testid="priority"][name^="priorities['.$use.']"]') as $select) {
            $chosen[] = (string) $select->querySelector('option[selected]')?->getAttribute('value');
        }

        return $chosen;
    }

    /**
     * The form of the priorities as the browser would send it, with some numbers changed: its address, its
     * own fields and every Priority that names it, each with the number drawn chosen or the one given.
     *
     * @param  string  $html  The page.
     * @param  array<string, array<string, string>>  $changes  The numbers chosen, by column and by the plugin's id.
     * @return array{action: string, fields: array<string, mixed>}
     */
    private static function prioritiesForm(string $html, array $changes): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $document->getElementById('paymentPriorities');
        self::assertInstanceOf(Element::class, $form);
        $fields = [];
        foreach ($form->querySelectorAll('input[name]') as $input) {
            $fields[(string) $input->getAttribute('name')] = (string) $input->getAttribute('value');
        }
        $priorities = [];
        foreach ($document->querySelectorAll('select[form="paymentPriorities"]') as $select) {
            if (preg_match('/^priorities\[([a-zA-Z]+)\]\[([^\]]+)\]$/', (string) $select->getAttribute('name'), $named) !== 1) {
                self::fail('A Priority names its column and its plugin.');
            }
            [, $use, $id] = $named;
            $priorities[$use][$id] = $changes[$use][$id] ?? (string) $select->querySelector('option[selected]')?->getAttribute('value');
        }
        $fields['priorities'] = $priorities;

        return ['action' => (string) $form->getAttribute('action'), 'fields' => $fields];
    }

    /**
     * What a call sent, as arrays all through, so a test compares it with the value it expects.
     *
     * @param  array<string, mixed>  $call  The call, as the scripted client kept it.
     * @return array<string, mixed>
     */
    private static function body(array $call): array
    {
        $body = json_decode((string) json_encode($call['body']), true);
        self::assertIsArray($body);

        return $body;
    }

    /**
     * The answer of readPaymentSettings.
     *
     * @param  list<array<string, mixed>>  $plugins  The rows.
     * @param  array<string, list<string>>  $uses  The matrix.
     * @param  list<array<string, mixed>>  $sources  The import sources.
     * @param  string  $usesTag  The matrix's tag.
     * @return array<string, mixed>
     */
    private static function settings(array $plugins, array $uses, array $sources = [], string $usesTag = self::USES_TAG): array
    {
        return [
            'etag' => '"r2c3d4e5f60718293a4b5c6d7e8f90a1b"',
            'uses' => self::setting('paymentsPluginUses', $uses, tag: $usesTag),
            'plugins' => $plugins,
            'importedPayments' => self::setting('paymentReportsImportedPaymentsPlugin', [], keyed: true, tag: self::REFUNDS_TAG),
            'sources' => $sources,
        ];
    }

    /**
     * A setting as the API answers it.
     *
     * @param  string  $key  Its key.
     * @param  array<array-key, mixed>  $value  Its value, as JSON writes it.
     * @param  bool  $keyed  Whether it is kept by key.
     * @param  string  $tag  Its tag.
     * @return array<string, mixed>
     */
    private static function setting(string $key, array $value, bool $keyed = false, string $tag = self::USES_TAG): array
    {
        return ['etag' => $tag, 'key' => $key, 'secret' => false, 'isSet' => true, 'type' => 'structured', 'keyed' => $keyed, 'value' => $value === [] ? new \stdClass : $value, 'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'default' => new \stdClass];
    }

    /**
     * A row of the matrix.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  array{bool, bool, bool}  $allowed  Its yes or no in each column, in order.
     * @param  array{?string, ?string, ?string}  $reasons  Why a yes cannot be given in each column.
     * @return array<string, mixed>
     */
    private static function plugin(string $word, string $name, array $allowed, bool $fits = true, ?string $unfitReason = null, array $reasons = [null, null, null]): array
    {
        return [
            'id' => A::id($word), 'etag' => '"r3d4e5f60718293a4b5c6d7e8f90a1b2c"', 'name' => $name, 'fits' => $fits, 'unfitReason' => $unfitReason,
            'recurringCharges' => ['allowed' => $allowed[0], 'reason' => $reasons[0]],
            'singlePayments' => ['allowed' => $allowed[1], 'reason' => $reasons[1]],
            'adminCharges' => ['allowed' => $allowed[2], 'reason' => $reasons[2]],
        ];
    }

    /**
     * An import source with its choices.
     *
     * @param  string  $name  Its name.
     * @param  ?string  $pluginId  The plugin its payments are refunded through.
     * @param  list<array<string, mixed>>  $choices  Its choices.
     * @return array<string, mixed>
     */
    private static function source(string $name, ?string $pluginId, array $choices): array
    {
        return ['name' => $name, 'pluginId' => $pluginId, 'choices' => $choices];
    }

    /**
     * A plugin a source's refunds can be sent through.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @param  ?string  $reason  Why it cannot be chosen; null where it can.
     * @return array<string, mixed>
     */
    private static function choice(string $word, string $name, ?string $reason): array
    {
        return ['id' => A::id($word), 'etag' => '"r4e5f60718293a4b5c6d7e8f90a1b2c3d"', 'name' => $name, 'available' => $reason === null, 'reason' => $reason];
    }
}
