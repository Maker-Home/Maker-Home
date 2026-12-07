<?php

declare(strict_types=1);

namespace Tests\Feature\MemberPaymentsScreens;

use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentPluginUse;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Payments\PaymentsSettings;
use Database\Fixtures\MemberPaymentsScreensFixture;
use Database\Fixtures\PaymentPluginUsesFixture;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\Recovery\RecoveryTestCase;

/**
 * What the browser specs of the Payments page, the checkout and the pay link stand on: a member who owes
 * one overdue invoice, and a pay link whose secret, exchanged through the API, reads the case of that
 * invoice and nothing else. Where a spec asks two ways to pay, the second development payment plugin is offered
 * to customers after the first, and otherwise it is offered nowhere. The run puts the first in use with a yes
 * in every column before any spec. Those tests read the development plugins' folder as the browser stage does.
 */
final class MemberPaymentsScreensFixtureTest extends RecoveryTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aMemberPaymentsScreensPassword';

    public function test_its_member_owes_one_overdue_invoice_they_read_themselves(): void
    {
        $made = $this->app->make(MemberPaymentsScreensFixture::class)->member(self::PASSWORD);
        [, $asMember] = $this->signedIn(person: $made['person']);

        $this->callOperation('GET', '/api/v1/people/'.$made['person']->public_id.'/invoices', headers: $asMember)->assertStatus(200)
            ->assertJsonPath('items.0.id', $made['invoice']->public_id)->assertJsonPath('items.0.owed.amount', 2500)->assertJsonPath('items.0.overdue', true);
    }

    public function test_its_pay_link_exchanges_for_a_token_that_reads_the_case_of_that_invoice(): void
    {
        $made = $this->app->make(MemberPaymentsScreensFixture::class)->payLink(self::PASSWORD);
        $this->assertStringStartsWith('/pay?link=', $made['payLink']);
        $secret = rawurldecode(substr($made['payLink'], strlen('/pay?link=')));

        $exchanged = $this->callOperation('POST', '/api/v1/linkSessions', ['secret' => $secret])->assertStatus(201)->assertJsonPath('type', 'payOverdue');
        $case = (string) $exchanged->json('recordId');

        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case, headers: ['Authorization' => 'Bearer '.$exchanged->json('token')])->assertStatus(200)
            ->assertJsonPath('owed.amount', 2500)->assertJsonPath('lines.0.invoiceId', $made['invoice']->public_id);

        // The case would go on sending its messages to a later test's job: it is paid, as the link's page pays it, so nothing of it is due and its token stops.
        $this->ledgerRows->pay($made['invoice']);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case, headers: ['Authorization' => 'Bearer '.$exchanged->json('token')])->assertStatus(401);
        [, $asMember] = $this->signedIn(person: $made['person']);
        $this->callOperation('GET', '/api/v1/recoveryCases/'.$case, headers: $asMember)->assertStatus(200)->assertJsonPath('owed.amount', 0)->assertJsonPath('standing', 'recovered');
    }

    public function test_with_a_second_plugin_customers_are_offered_both_in_that_order_and_an_admin_the_first(): void
    {
        $this->readDevelopmentPlugins();

        $this->undone(function (): void {
            $made = $this->app->make(MemberPaymentsScreensFixture::class)->member(self::PASSWORD, secondPlugin: true);

            $this->assertSame([true, true], [$made['plugin'], $made['secondPlugin']]);
            [$first, $second] = [$this->developmentPluginId('SamplePayments'), $this->developmentPluginId('SamplePaymentsTwo')];
            foreach ($this->offered($first, $second) as $use => $ours) {
                $this->assertSame(PaymentPluginUse::from($use)->isCustomers() ? [$first, $second] : [$first], $ours, $use);
            }
        });
    }

    public function test_without_a_second_plugin_only_the_first_is_offered_even_after_a_call_with_it(): void
    {
        $this->readDevelopmentPlugins();

        $this->undone(function (): void {
            $fixture = $this->app->make(MemberPaymentsScreensFixture::class);
            $fixture->member(self::PASSWORD, secondPlugin: true);

            $made = $fixture->member(self::PASSWORD);

            $this->assertSame([true, false], [$made['plugin'], $made['secondPlugin']]);
            [$first, $second] = [$this->developmentPluginId('SamplePayments'), $this->developmentPluginId('SamplePaymentsTwo')];
            $this->assertSame(PluginState::InUse, $this->app->make(PluginRegistry::class)->find($second)?->state, 'It is left on.');
            foreach ($this->offered($first, $second) as $use => $ours) {
                $this->assertSame([$first], $ours, $use);
            }
        });
    }

    public function test_the_run_puts_the_development_plugin_in_use_with_a_yes_in_every_column(): void
    {
        $this->readDevelopmentPlugins();

        $this->undone(function (): void {
            $this->assertTrue($this->app->make(PaymentPluginUsesFixture::class)->development());

            [$first, $second] = [$this->developmentPluginId('SamplePayments'), $this->developmentPluginId('SamplePaymentsTwo')];
            $this->assertSame(PluginState::InUse, $this->app->make(PluginRegistry::class)->find($first)?->state);
            foreach ($this->offered($first, $second) as $use => $ours) {
                $this->assertSame([$first], $ours, $use);
            }
        });
    }

    /**
     * Run a test's body in a transaction that is rolled back, so the payment settings and the plugins the
     * fixture stores are not left in the database the run's other tests share.
     *
     * @param  \Closure(): void  $body  The test's body.
     */
    private function undone(\Closure $body): void
    {
        DB::beginTransaction();
        try {
            $body();
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }
    }

    /**
     * Read the development plugins' folder, as the browser stage's server does.
     */
    private function readDevelopmentPlugins(): void
    {
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * The id of a development plugin on this machine.
     *
     * @param  string  $name  Its manifest's name.
     */
    private function developmentPluginId(string $name): string
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                return $plugin->id->value;
            }
        }
        $this->fail("{$name} is not on this machine.");
    }

    /**
     * Which of the two development payment plugins each column of the payment settings offers, in its order,
     * as stored; another test's plugins are left out.
     *
     * @param  string  $first  The first's id.
     * @param  string  $second  The second's id.
     * @return array<string, list<string>> By column.
     */
    private function offered(string $first, string $second): array
    {
        $settings = $this->app->make(SettingsStore::class);
        $stored = (array) $settings->storedValue($settings->declared(PaymentsSettings::PLUGIN_USES) ?? throw new \LogicException('The matrix is declared.'));
        $offered = [];
        foreach (PaymentPluginUse::cases() as $use) {
            $ids = is_array($stored[$use->value] ?? null) ? $stored[$use->value] : [];
            $offered[$use->value] = array_values(array_filter($ids, static fn (mixed $id): bool => $id === $first || $id === $second));
        }

        return $offered;
    }
}
