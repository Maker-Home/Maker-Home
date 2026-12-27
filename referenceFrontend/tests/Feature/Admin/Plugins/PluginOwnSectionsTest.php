<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Plugins;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Plugins\InvokePluginAction;
use App\Http\Controllers\Admin\Plugins\ShowPlugin;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Session\Session;
use Tests\Feature\Admin\IntegrationScreenTestCase;
use Tests\Support\InPlace;
use Tests\Support\PluginAnswers;

/**
 * The sections a plugin describes of its page, each drawn by its type with the kit's components, a text by the
 * documents' renderer with markup drawn as typed, an action drawn disabled with the kit's sentence or the
 * plugin's reason, a section an action opens drawn on its own page, a table a page at a time, and a press
 * answered as every write is (INT-6, SEC-19, API-5).
 */
final class PluginOwnSectionsTest extends IntegrationScreenTestCase
{
    private const string PLUGIN_ID = 'Plug000P';

    private const string PLUGIN_PATH = '/api/v1/plugins/'.self::PLUGIN_ID;

    private const string PAGE = '/admin/plugins/'.self::PLUGIN_ID;

    /** What a person who may view a plugin and use its actions holds. */
    private const array USES = [PermissionKey::SystemPluginView, PermissionKey::SystemPluginSettingView, PermissionKey::SystemPluginInvoke];

    public function test_each_type_is_drawn_by_the_kit_and_a_text_by_the_documents_renderer_with_markup_as_typed(): void
    {
        $this->holding(...self::USES);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $sections = InPlace::part($html, 'pluginSections');
        $this->assertStringContainsString('<strong>each night</strong>', $sections, 'The plugin\'s Markdown is drawn by the documents\' renderer.');
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $sections, 'Markup the plugin wrote is drawn as the text it is.');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('Sample account', $sections, 'Facts of the plugin\'s own.');
        $this->assertStringContainsString('Pat Sample', $sections, 'A person a cell names is drawn by the kit\'s person link.');
        $this->assertStringContainsString('href="'.url('/admin/areas/AreaOne1').'" data-testid="pluginRecordLink">Woodshop</a>', $sections, 'A record a cell names leads to its page.');
        $this->assertStringContainsString('$45.00', $sections);
        $this->assertStringContainsString('section=payouts', $sections, 'The table\'s next page is the plugin\'s page with the table named.');
        $this->assertStringNotContainsString('data-testid="pluginForm-invoice"', $sections, 'A form an action opens is drawn on its own page only.');
        $this->assertMatchesRegularExpression('#<a [^>]*href="'.preg_quote(url(self::PAGE.'/sections/invoice'), '#').'"[^>]*data-mh-modal[^>]*data-mh-target="'.ShowPlugin::SECTIONS.'"#', $sections, 'The action that opens the form opens it in the dialog.');
        $this->assertMatchesRegularExpression('#<form method="post" action="'.preg_quote(url(self::PAGE.'/sections/tools/invoke'), '#').'" data-mh-target="'.ShowPlugin::SECTIONS.'" data-testid="pluginAction-syncNow">#', $sections, 'An action done at once is a press in place.');
        $this->assertMatchesRegularExpression('#<button type="button"[^>]*disabled[^>]*title="Nothing to archive yet\."[^>]*data-testid="pluginAction-archive"#', $sections, 'An action the plugin does not offer now is drawn disabled with its reason.');
        $this->assertMatchesRegularExpression('#<button type="button"[^>]*disabled[^>]*title="'.preg_quote(NoPermission::WORDS, '#').'"[^>]*data-testid="pluginAction-refused"#', $sections, 'An action whose permission the person lacks is drawn disabled with the kit\'s sentence.');
        $this->assertStringContainsString('#pluginSection-about', InPlace::part($html, 'pluginHead'), 'The head links the plugin\'s sections.');
    }

    public function test_a_person_who_may_not_use_the_plugins_actions_sees_every_action_disabled_with_the_kits_sentence(): void
    {
        $this->holding(PermissionKey::SystemPluginView, PermissionKey::SystemPluginSettingView);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());

        $sections = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'pluginSections');

        $this->assertMatchesRegularExpression('#<button type="button"[^>]*disabled[^>]*title="'.preg_quote(NoPermission::WORDS, '#').'"[^>]*data-testid="pluginAction-syncNow"#', $sections);
        $this->assertStringNotContainsString('<form method="post" action="'.url(self::PAGE.'/sections/tools/invoke'), $sections, 'No action is a form to send.');
    }

    public function test_a_form_an_action_opens_is_its_own_page_with_its_fields_and_save_and_a_table_its_own_page_to_read(): void
    {
        $this->holding(...self::USES);
        $this->api->respond('GET', self::PLUGIN_PATH.'/sections/invoice', 200, self::form());
        $this->api->respond('GET', self::PLUGIN_PATH.'/sections/payouts', 200, self::table());

        $form = (string) $this->get(self::PAGE.'/sections/invoice')->assertOk()->getContent();
        $table = (string) $this->get(self::PAGE.'/sections/payouts')->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-modal-body', $form);
        $this->assertStringContainsString('name="values[note]"', $form);
        $this->assertStringContainsString('name="picks[account]"', $form);
        $this->assertMatchesRegularExpression('#<option value="acct-2"\s*>Savings</option>#', $form, 'A choice is one of the field\'s own.');
        $this->assertStringContainsString('name="action" value="sendInvoice"', $form);
        $this->assertMatchesRegularExpression('#<button type="submit"[^>]*>\s*Send invoice\s*</button>#', $form, 'Save says what the action does.');
        $this->assertStringContainsString('data-mh-modal-body', $table);
        $this->assertStringContainsString('Woodshop', $table);
    }

    public function test_a_press_is_answered_with_the_plugins_sentence_and_redraws_its_sections_in_place(): void
    {
        $this->holding(...self::USES);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('POST', self::PLUGIN_PATH.'/invoke', 200, ['message' => 'Did syncNow.', 'plugin' => self::plugin()]);
        $page = url(self::PAGE);

        $answer = $this->call('POST', self::PAGE.'/sections/tools/invoke', ['action' => 'syncNow', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::pressed(ShowPlugin::SECTIONS, $page));
        $said = (string) json_encode($this->app->make(Session::class)->all());
        $redrawn = (string) $this->get($page, InPlace::read(ShowPlugin::SECTIONS))->assertOk()->getContent();

        $answer->assertStatus(204);
        $this->assertStringContainsString('Did syncNow.', $said, 'What the plugin did is kept for the page.');
        $this->assertStringContainsString('Did syncNow.', InPlace::part($redrawn, 'pluginSections'), 'It stands at the head of the plugin\'s sections, drawn again.');
        $call = $this->onlyCallTo('POST', self::PLUGIN_PATH.'/invoke');
        $this->assertSame(['action' => 'syncNow'], $call['body']);
    }

    public function test_a_forms_values_go_as_its_fields_types_and_a_refusal_is_drawn_under_the_fields_and_one_without_beside_the_control(): void
    {
        $this->holding(...self::USES);
        $this->api->always('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->always('GET', self::PLUGIN_PATH.'/sections/invoice', 200, self::form());
        $this->api->respond('POST', self::PLUGIN_PATH.'/invoke', 400, self::refusal('invalidArgument', 'Some fields aren\'t valid. Check them and try again.', ['values.note' => 'This field is needed.']));
        $this->api->respond('POST', self::PLUGIN_PATH.'/invoke', 422, self::refusal('actionRefused', 'The company is closed for the night.'));
        $own = url(self::PAGE.'/sections/invoice');

        $this->from($own)->post(self::PAGE.'/sections/invoice/invoke', ['action' => 'sendInvoice', 'form' => '1', 'ownPage' => '1', 'values' => ['note' => '', 'copies' => '2', 'urgent' => '1'], 'picks' => ['account' => 'acct-2'], 'idempotencyKey' => str_repeat('b', 32)])
            ->assertRedirect($own);
        $refusedForm = (string) $this->get(self::PAGE.'/sections/invoice')->assertOk()->getContent();
        $this->post(self::PAGE.'/sections/tools/invoke', ['action' => 'syncNow', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect(url(self::PAGE));
        $kept = (string) json_encode($this->app->make(Session::class)->all());
        $refusedPress = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $sent = $this->api->callsTo('POST', self::PLUGIN_PATH.'/invoke')[0]['body'];
        $this->assertSame(['action' => 'sendInvoice', 'values' => ['note' => null, 'copies' => 2, 'urgent' => true], 'picks' => ['account' => ['id' => 'acct-2', 'name' => 'Savings']]], $sent, 'Each value goes as its field\'s type.');
        $this->assertStringContainsString('This field is needed.', $refusedForm, 'A refusal with fields is drawn under them, in the form.');
        $this->assertStringContainsString('"form":"'.InvokePluginAction::form('syncNow').'"', $kept, 'A refusal without fields names the pressed action\'s form.');
        $this->assertStringContainsString('The company is closed for the night.', InPlace::part($refusedPress, 'pluginSections'), 'It is drawn beside the control.');
    }

    public function test_a_later_page_of_a_table_is_read_beside_the_plugin(): void
    {
        $this->holding(...self::USES);
        $this->api->respond('GET', self::PLUGIN_PATH, 200, self::plugin());
        $this->api->respond('GET', self::PLUGIN_PATH.'/sections/payouts', 200, self::table('Second page row'));

        $html = (string) $this->get(self::PAGE.'?section=payouts&sectionCursor=c2')->assertOk()->getContent();

        $this->assertSame(['cursor' => 'c2'], $this->onlyCallTo('GET', self::PLUGIN_PATH.'/sections/payouts')['query']);
        $this->assertStringContainsString('Second page row', InPlace::part($html, 'pluginSections'));
    }

    /**
     * The plugin as readPlugin answers it to a person shown no settings: a section of every type it describes.
     *
     * @return array<string, mixed>
     */
    private static function plugin(): array
    {
        $entry = static fn (string $key, string $label, array $more = []): array => ['key' => $key, 'etag' => '"r'.substr(hash('sha256', $key), 0, 32).'"', 'label' => $label, 'permission' => 'system.pluginSetting.view', 'mayInvoke' => true, 'enabled' => true, 'disabledReason' => null, 'confirm' => null, 'opens' => null, ...$more];

        return PluginAnswers::without(self::PLUGIN_ID, 'Page plugin', 'messageTransportInterface', [
            PluginAnswers::section('text', ['text' => "Payouts are read **each night**.\n\n<script>alert(1)</script>"], 'about', 'About'),
            PluginAnswers::section('facts', ['lines' => [['label' => 'Account', 'value' => 'Sample account', 'at' => null, 'tone' => null]]], 'account', 'Account'),
            PluginAnswers::section('actions', ['actions' => [
                $entry('syncNow', 'Sync now'),
                $entry('archive', 'Archive', ['enabled' => false, 'disabledReason' => 'Nothing to archive yet.']),
                $entry('refused', 'Try it', ['mayInvoke' => false, 'confirm' => 'Try it now?']),
                $entry('openForm', 'Send invoice', ['opens' => 'invoice']),
            ]], 'tools', 'Tools'),
            self::form(),
            self::table(),
        ]);
    }

    /**
     * The plugin's form, as a section.
     *
     * @return array<string, mixed>
     */
    private static function form(): array
    {
        $field = static fn (string $key, string $type, array $more = []): array => ['key' => $key, 'etag' => '"r'.substr(hash('sha256', $key), 0, 32).'"', 'type' => $type, 'label' => ucfirst($key), 'description' => null, 'needed' => false, 'secret' => false, 'choices' => [], 'value' => null, 'choice' => null, ...$more];

        return PluginAnswers::section('form', ['fields' => [
            $field('note', 'text', ['needed' => true]),
            $field('copies', 'integer'),
            $field('urgent', 'boolean'),
            $field('account', 'choice', ['choices' => [['id' => 'acct-1', 'etag' => '"r8b8c45cbbf715c45e3a9e90d9db1d8ff"', 'name' => 'Checking'], ['id' => 'acct-2', 'etag' => '"r28d68f2c073f0b98517430004dd360ea"', 'name' => 'Savings']]]),
        ], 'action' => ['key' => 'sendInvoice', 'etag' => '"r9fb162bfa0b76a54b699178819316930"', 'label' => 'Send invoice', 'permission' => 'system.pluginSetting.view', 'mayInvoke' => true, 'enabled' => true, 'disabledReason' => null, 'confirm' => null, 'opens' => null]], 'invoice', 'Send an invoice');
    }

    /**
     * The plugin's table, as a section, at a page.
     *
     * @param  string  $note  The note of its first row.
     * @return array<string, mixed>
     */
    private static function table(string $note = 'First row'): array
    {
        $cell = static fn (string $column, array $more): array => ['column' => $column, 'text' => null, 'number' => null, 'money' => null, 'at' => null, 'boolean' => null, 'tone' => null, 'recordType' => null, 'person' => null, 'reference' => null, ...$more];

        return PluginAnswers::section('table', [
            'columns' => [['key' => 'who', 'etag' => '"r00000000000000000000000000000c01"', 'heading' => 'Who', 'type' => 'reference'], ['key' => 'where', 'etag' => '"r00000000000000000000000000000c02"', 'heading' => 'Where', 'type' => 'reference'], ['key' => 'amount', 'etag' => '"r00000000000000000000000000000c03"', 'heading' => 'Amount', 'type' => 'money'], ['key' => 'note', 'etag' => '"r00000000000000000000000000000c04"', 'heading' => 'Note', 'type' => 'text']],
            'items' => [['cells' => [
                $cell('who', ['recordType' => 'person', 'person' => ['id' => 'PersonP1', 'etag' => '"recc2ec1c2224ab2771d8b7fbb647f0f2"', 'name' => 'Pat Sample', 'photoUrl' => null]]),
                $cell('where', ['recordType' => 'area', 'reference' => ['id' => 'AreaOne1', 'etag' => '"rb362887e211dc6469042a3887f7f929d"', 'name' => 'Woodshop']]),
                $cell('amount', ['money' => ['amount' => 4500, 'currency' => 'USD']]),
                $cell('note', ['text' => $note]),
            ]]],
            'nextCursor' => 'c2', 'previousCursor' => null,
        ], 'payouts', 'Payouts');
    }
}
