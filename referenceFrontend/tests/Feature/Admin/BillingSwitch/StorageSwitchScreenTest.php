<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\BillingSwitch;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\BillingSwitch\ListStorageAtTheStore;
use App\Http\Middleware\RespondToModal;
use App\Support\Admin\IdempotencyKeys;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;
use Tests\Support\ItemAnswers as I;

/**
 * The Storage billed at the store tab of the Billing switch page, with the client faked: Paid days end before asks the
 * list for the days up to the day before, Switch sends the day typed with its own key and redraws the rows in place, a refusal is drawn in its open box with the day kept, and Switch is
 * drawn disabled for a person who may not switch billing (MIG-28).
 */
final class StorageSwitchScreenTest extends AdminScreenTestCase
{
    /** The list's path on the API. */
    private const string LIST = '/api/v1/recurringItems';

    /** The tab's address. */
    private const string PAGE = 'http://localhost/admin/billing-switch/storage';

    /** The permissions of an admin who may switch storage. */
    private const array SWITCHER = ['money.billerSwitch.view', 'money.billerSwitch.recordHandedOverMethods', 'money.billerSwitch.switchBiller', 'members.itemWaitlistEntry.view', 'members.recurringItem.view'];

    public function test_the_tab_lists_the_storage_the_store_bills_and_the_tabs_switch_in_place(): void
    {
        $this->signInHolding(self::SWITCHER);
        $this->api->respond('GET', self::LIST, 200, A::list([self::atTheStore('tote', 'Sample Holder')], 'nextRows'));

        $page = $this->get(self::PAGE);

        self::assertAdminPage($page);
        $this->assertSame(['billedBy' => 'importSource', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
        $page->assertSeeInOrder(['Holder', 'Item', 'Unit', 'Paid through', 'Sample Holder', 'Storage bin', '14, Rack B', '31 Jan 2030']);
        $page->assertSee('href="http://localhost/admin/billing-switch" data-mh-target="tabHead tabStrip tabPanel" data-mh-tab', false);
        $this->assertMatchesRegularExpression('#id="tab-admin-billingSwitch-storage"\s+aria-current="page"\s*>Storage billed at the store</a>#', (string) $page->getContent());
        $page->assertSee('Switch this storage to billing here. Stop its charge at the store at the same time.');
        $page->assertSee('href="http://localhost/admin/billing-switch/storage?cursor=nextRows"', false);
    }

    public function test_paid_days_ending_before_a_day_ask_the_list_for_those_ending_by_the_day_before(): void
    {
        $this->signInHolding([...self::SWITCHER, 'members.membership.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::atTheStore('tote', 'Sample Holder')]));

        $this->get(self::PAGE.'?expiringBefore=2030-03-01')->assertOk();

        $this->assertSame(['until' => '2030-02-28', 'billedBy' => 'importSource', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::LIST)[0]['query']);
    }

    public function test_switch_sends_the_day_as_typed_with_its_key_in_place_and_the_row_leaves(): void
    {
        $this->signInHolding(self::SWITCHER);
        $put = '/api/v1/recurringItems/'.A::id('tote').'/switchBiller';
        $this->api->respond('POST', $put, 200, self::atTheStore('tote', 'Sample Holder', ['billedBy' => 'here']));
        $this->api->respond('GET', self::LIST, 200, A::list([self::atTheStore('shelf', 'Other Holder')]));
        $key = str_repeat('a', 32);

        $this->call('PUT', '/admin/billing-switch/recurring-items/'.A::id('tote').'/biller', ['paidThrough' => '2030-02-28', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => $key], [], [], InPlace::pressed(ListStorageAtTheStore::ROWS, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $html = (string) $this->get(self::PAGE, InPlace::read(ListStorageAtTheStore::ROWS))->assertOk()->getContent();

        $sent = $this->api->callsTo('POST', $put);
        $this->assertSame(['billedBy' => 'here', 'paidThrough' => '2030-02-28'], $sent[0]['body']);
        $this->assertSame($key, $sent[0]['headers']['Idempotency-Key']);
        $rows = InPlace::part($html, ListStorageAtTheStore::ROWS);
        $this->assertStringNotContainsString('id="storage-'.A::id('tote').'"', $rows, 'The switched holding has left the tab.');
        $this->assertStringContainsString('Other Holder', $rows);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertStringContainsString('data-testid="switchedNext">Sample Holder&#039;s Storage bin is billed here now. Stop its charge at the store.</p>', $html, 'The list drawn again says what is left to do at the store.');
    }

    public function test_a_refused_switch_is_drawn_in_its_open_box_with_the_day_kept(): void
    {
        $this->signInHolding(self::SWITCHER);
        $message = 'The store bills a term at a time, so the day it is paid through can\'t be more than a term from today. Check the day and try again.';
        $this->api->respond('POST', '/api/v1/recurringItems/'.A::id('tote').'/switchBiller', 400, A::refusal('invalidArgument', $message, ['paidThrough' => $message]));
        $this->api->respond('GET', self::LIST, 200, A::list([self::atTheStore('tote', 'Sample Holder')]));

        $this->from(self::PAGE)->put('/admin/billing-switch/recurring-items/'.A::id('tote').'/biller', ['paidThrough' => '2032-06-30', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('b', 32)])->assertRedirect(self::PAGE);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="storageSwitch" open="" data-mh-confirm-action-opens=""', $html);
        $this->assertStringContainsString('The store bills a term at a time, so the day it is paid through can\'t be more than a term from today.', $html);
        $this->assertMatchesRegularExpression('#<input type="date" class="form-control is-invalid" id="storage-'.A::id('tote').'-paidThrough" name="paidThrough" value="2032-06-30"#', $html);
    }

    public function test_switch_sends_the_holdings_tag_as_its_row_gave_it_and_a_change_since_is_drawn_in_its_open_box_keeping_the_tag_sent(): void
    {
        $this->signInHolding(self::SWITCHER);
        $drawn = '"l00000000000000000000000000000001"';
        $this->api->respond('GET', self::LIST, 200, A::list([['etag' => $drawn] + self::atTheStore('tote', 'Sample Holder')]));
        $this->api->respond('POST', '/api/v1/recurringItems/'.A::id('tote').'/switchBiller', 412, A::refusal('changedSinceRead', self::CHANGED_SINCE));
        $this->api->respond('GET', self::LIST, 200, A::list([['etag' => '"l0000000000000000000000000000beef"'] + self::atTheStore('tote', 'Sample Holder')]));
        $tagOf = static fn (string $html): string => preg_match('#id="storageSwitch-'.A::id('tote').'".*?name="etag" value="([^"]*)"#s', $html, $found) === 1 ? html_entity_decode($found[1]) : '';

        $first = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->from(self::PAGE)->put('/admin/billing-switch/recurring-items/'.A::id('tote').'/biller', ['paidThrough' => '2030-02-28', 'etag' => $drawn, IdempotencyKeys::FIELD => str_repeat('d', 32)])->assertRedirect(self::PAGE);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertSame($drawn, $tagOf($first));
        $this->assertSame($drawn, $this->api->callsTo('POST', '/api/v1/recurringItems/'.A::id('tote').'/switchBiller')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-testid="storageSwitch" open="" data-mh-confirm-action-opens=""', $html);
        $this->assertStringContainsString(self::CHANGED_SINCE, $html);
        $this->assertSame($drawn, $tagOf($html), 'The refused form keeps the tag it sent.');
    }

    public function test_a_switch_the_server_asks_to_confirm_opens_the_dialog_and_is_sent_again_as_typed(): void
    {
        $this->signInHolding(self::SWITCHER);
        $put = '/api/v1/recurringItems/'.A::id('tote').'/switchBiller';

        $again = $this->sendThroughReauthentication(
            'POST', $put, 200, self::atTheStore('tote', 'Sample Holder', ['billedBy' => 'here']),
            self::PAGE, 'PUT', '/admin/billing-switch/recurring-items/'.A::id('tote').'/biller',
            ['paidThrough' => '2030-02-28', 'etag' => self::SAMPLE_TAG, IdempotencyKeys::FIELD => str_repeat('c', 32)], 'switchRecurringItemBiller', ['recurringItemId' => A::id('tote')],
        );

        $again->assertRedirect(self::PAGE);
        $this->assertSame(['billedBy' => 'here', 'paidThrough' => '2030-02-28'], $this->api->callsTo('POST', $put)[1]['body']);
    }

    public function test_switch_is_drawn_disabled_with_its_words_for_a_person_who_may_not_switch_billing(): void
    {
        $this->signInHolding(['money.billerSwitch.view', 'members.itemWaitlistEntry.view', 'members.recurringItem.view']);
        $this->api->respond('GET', self::LIST, 200, A::list([self::atTheStore('tote', 'Sample Holder')]));

        $rows = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ListStorageAtTheStore::ROWS);

        InPlace::assertDisabledIn($rows, 'storageSwitch', 'Needs permission to switch billing');
        $this->assertStringNotContainsString('<form', $rows);
        // Every filter of the list is shown with the permission to view memberships, so without it the bar has no form.
        $this->assertControlsDisabledNotLeftOut(self::PAGE, [PermissionKey::MembersItemWaitlistEntryView, PermissionKey::MembersRecurringItemView], function (): void {
            $this->api->respond('GET', self::LIST, 200, A::list([self::atTheStore('tote', 'Sample Holder')]));
        }, ['listForm', 'apply']);
    }

    /**
     * A holding the store bills, as the list answers it.
     *
     * @param  string  $word  Its id's word, and its holder's.
     * @param  string  $name  Its holder's name.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function atTheStore(string $word, string $name, array $fields = []): array
    {
        return I::holding($word, $word.'Holder', $name, ['billedBy' => 'importSource', 'paidThrough' => '2030-01-31', ...$fields]);
    }
}
