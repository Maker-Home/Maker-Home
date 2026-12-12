<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use Tests\Feature\Admin\Money\AccountingPostingsTest;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\InPlace;

/**
 * The card Books of a person's page (docs/design.md QBO-3, QBO-4, W-150): the person's customer and vendor in
 * the books, and Set vendor, named by the accounting plugin, whose form picks from its list of vendors and
 * saves with the form's key, redrawing the card.
 */
final class PersonPayeesCardTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string PLUGIN_ID = 'PluginId0000000000000Q';

    public function test_the_card_lists_the_books_ids_and_offers_set_vendor_named_by_the_plugin(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['roles' => [], 'memberships' => []]));
        $this->api->respond('GET', self::PERSON.'/accountingPayees', 200, self::page([['etag' => '"r1"', 'plugin' => 'QuickBooks', 'type' => 'customer', 'reference' => '58', 'name' => 'Sample Person']]));
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([['id' => self::PLUGIN_ID, 'etag' => '"r2"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
        $this->api->respond('GET', '/api/v1/accountingPostings', 200, self::page([AccountingPostingsTest::posting('posting', 'personPayment', 'needsPerson')]));
        $this->answerOtherSections(self::OTHER);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personPayees');
        $asked = $this->api->callsTo('GET', '/api/v1/accountingPostings')[0]['query'];

        $this->assertStringContainsString('Customer', $card);
        $this->assertStringContainsString('>58<', $card);
        $this->assertStringContainsString('Set QuickBooks vendor', $card);
        $this->assertStringContainsString('href="'.url(self::PAGE.'/accountingPayees/new').'?type=vendor"', $card);
        $this->assertSame(['state' => 'needsPerson', 'personId' => self::OTHER, 'limit' => '1'], $asked, 'Whether a posting of theirs waits for a person.');
    }

    public function test_set_vendor_is_offered_only_while_a_posting_waits_for_a_person(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER, ['roles' => [], 'memberships' => []]));
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([['id' => self::PLUGIN_ID, 'etag' => '"r2"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
        $this->answerOtherSections(self::OTHER);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), 'personPayees');

        $this->assertStringNotContainsString('Set QuickBooks vendor', $card);
    }

    public function test_a_vendor_taken_by_another_person_is_refused_in_the_form_and_the_picker_is_disabled_without_the_permission(): void
    {
        $this->holding(...array_values(array_filter(PermissionKey::cases(), static fn (PermissionKey $key): bool => $key !== PermissionKey::SystemPluginConnect)));
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([['id' => self::PLUGIN_ID, 'etag' => '"r2"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/accountingPayees', 409, ContractAnswers::refusal('takenByAnother', 'That vendor is already another person\'s.'));
        $backTo = url(self::PAGE.'/accountingPayees/new').'?type=vendor';

        $this->from($backTo)->post(self::PAGE.'/accountingPayees', ['idempotencyKey' => 'formKey', 'type' => 'vendor', 'reference' => '77', 'name' => 'Sample Person'])->assertRedirect($backTo);
        $form = (string) $this->get(self::PAGE.'/accountingPayees/new?type=vendor')->assertOk()->getContent();

        $this->assertStringContainsString('That vendor is already another person&#039;s.', $form);
        $this->assertMatchesRegularExpression('#id="setAccountingPayeePick-field"[^>]*disabled#', $form, 'Without the permission to read the plugin\'s lists the picker is drawn disabled.');
    }

    public function test_set_vendor_picks_from_the_plugins_vendors_and_sends_the_pick_with_the_forms_key(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->respond('GET', '/api/v1/plugins', 200, self::page([['id' => self::PLUGIN_ID, 'etag' => '"r2"', 'name' => 'QuickBooks', 'capability' => 'accountingExporterInterface', 'sections' => [], 'filesMissing' => false]]));
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PERSON.'/accountingPayees', 201, ['etag' => '"r3"', 'plugin' => 'QuickBooks', 'type' => 'vendor', 'reference' => '77', 'name' => 'Sample Person']);

        $form = (string) $this->get(self::PAGE.'/accountingPayees/new?type=vendor')->assertOk()->getContent();
        $this->post(self::PAGE.'/accountingPayees', ['idempotencyKey' => 'formKey', 'type' => 'vendor', 'reference' => '77', 'name' => 'Sample Person'])->assertRedirect(url(self::PAGE));

        $this->assertStringContainsString('data-mh-combobox-source="'.e(url('/admin/plugins/'.self::PLUGIN_ID.'/choices').'?list=vendors').'"', $form);
        $this->assertStringContainsString('Set the QuickBooks vendor of', $form);
        $this->assertCount(1, $this->api->callsTo('POST', self::PERSON.'/accountingPayees'));
        $sent = $this->api->callsTo('POST', self::PERSON.'/accountingPayees')[0];
        $this->assertSame(['type' => 'vendor', 'reference' => '77', 'name' => 'Sample Person'], $sent['body']);
        $this->assertSame('formKey', $sent['headers']['Idempotency-Key'] ?? null);
    }
}
