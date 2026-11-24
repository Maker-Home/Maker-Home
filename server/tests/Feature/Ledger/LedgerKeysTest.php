<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * The ledger's lists of every payer's records called with an integration key (docs/design.md SEC-10,
 * SEC-28, API-5, REP-7, R129): a key that may list and may not see every payer's money, or every payer's
 * name, is refused naming the permission that would show it, and the refusal is counted against the key;
 * a key that sees both is given the items, and the pull is recorded as an export naming the key.
 */
final class LedgerKeysTest extends IntegrationKeysTestCase
{
    private LedgerFixture $ledger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = $this->app->make(LedgerFixture::class);
    }

    public function test_a_key_that_may_list_and_not_see_money_is_refused_naming_the_view_of_money_and_the_refusal_is_counted(): void
    {
        $key = $this->key(['money.invoice.view', 'money.charge.view', 'money.payment.view', 'money.refundOrder.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
        $subject = 'integrationKey:'.$key['id'];

        foreach (['/api/v1/invoices', '/api/v1/payments'] as $list) {
            $before = $this->refusals($subject);

            $this->callOperation('GET', $list, headers: $this->withKey($key['key']))->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'money.account.view', 'money.account.mine.view');

            $this->assertSame($before + 1, $this->refusals($subject), $list);
        }
    }

    public function test_a_key_that_may_list_and_see_money_and_not_names_is_refused_naming_the_view_of_names(): void
    {
        $key = $this->key(['money.invoice.view', 'money.charge.view', 'money.payment.view', 'money.refundOrder.view', 'money.account.view']);

        foreach (['/api/v1/invoices', '/api/v1/payments'] as $list) {
            $this->callOperation('GET', $list, headers: $this->withKey($key['key']))->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.person.view');
        }
    }

    public function test_a_key_that_may_list_and_see_money_and_names_is_given_the_items_and_each_pull_is_recorded_as_an_export(): void
    {
        $key = $this->key(['money.invoice.view', 'money.charge.view', 'money.payment.view', 'money.refundOrder.view', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view']);
        $payer = $this->app->make(PersonFixture::class)->person(name: 'Pulled Payer');
        $invoice = $this->ledger->invoice($payer, [600]);
        $payment = $this->ledger->pay($invoice);

        foreach (['/api/v1/invoices?personId='.$payer->public_id => $invoice->public_id, '/api/v1/payments?personId='.$payer->public_id => $payment->public_id] as $list => $id) {
            $before = $this->exports($key['id']);

            $items = (array) $this->callOperation('GET', $list, headers: $this->withKey($key['key']))->assertStatus(200)->json('items');

            $this->assertSame([[$id, ['id' => $payer->public_id, 'name' => 'Pulled Payer']]], ApiTestCase::withoutTags(array_map(static fn (array $item): array => [$item['id'], $item['payer']], $items)), $list);
            $this->assertSame($before + 1, $this->exports($key['id']), "{$list}: the pull is recorded as an export naming the key.");
        }
    }

    /**
     * A key given these permissions, made by an admin who holds them.
     *
     * @param  list<string>  $permissions  The permission keys.
     * @return array{id: string, key: string}
     */
    private function key(array $permissions): array
    {
        $admin = $this->admin([Area::System->value => Level::Manage, Area::Members->value => Level::Manage, Area::Money->value => Level::View], [Permission::ReportsReportRunExportPersonalData]);

        return $this->makeKey($admin['headers'], $permissions, ['expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')]);
    }

    /**
     * How many refusals of a permission are counted against a caller.
     *
     * @param  string  $subject  The caller as the log names it.
     */
    private function refusals(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', $subject)->sum('count');
    }

    /**
     * How many exports the trail records of a key.
     *
     * @param  string  $keyId  The key's id.
     */
    private function exports(string $keyId): int
    {
        return DB::table('audit_entries')->where('type', 'sensitiveRead')->where('action', 'exported')->where('record_type', 'integrationKey')->where('record_public_id', $keyId)->count();
    }
}
