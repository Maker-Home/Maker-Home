<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentPluginUse;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\PaymentReports\ImportedPaymentsPlugins;
use App\Services\Payments\PaymentPluginUses;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginManifest;
use App\Support\PaymentReports\PaymentReportsSettings;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Payments\GivenPaymentPluginUses;

/**
 * The payment settings (docs/design.md PAY-4, PAY-10, PAY-49, PAY-50, ADM-18, INT-15): the matrix takes
 * exactly its three lists, a yes only for a payment plugin that is on and fits, and one in a customer column
 * only for a plugin that takes payments at checkout; the setting that names the plugin refunding each import
 * source's payments takes only an installed source and a plugin that is on and can refund a charge made
 * elsewhere; a writer of either takes the plugins' state lock first; Disable is refused while either gives a
 * plugin work and allowed once it does not; a value that has stopped holding is listed as waiting; and the
 * page's one read answers every row, reason and tag. Payments are at stake, so each rule has its test.
 */
final class PaymentSettingsTest extends PaymentsTestCase
{
    public function test_the_matrix_takes_its_three_lists_of_plugins_that_can_take_their_yes_and_nothing_else(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $fields = $this->fakePlugin();
        $other = $this->fakePlugin();
        $off = $this->fakePlugin([], PluginState::Off);
        $source = $this->importSource();
        $unfit = $this->fakePlugin();
        $this->unfit($unfit);
        $value = static fn (array $recurring, array $single, array $admin): array => ['recurringCharges' => $recurring, 'singlePayments' => $single, 'adminCharges' => $admin];

        $this->assertNull($checks->problem(PaymentsSettings::PLUGIN_USES, $value([$fields->id->value, $other->id->value], [$other->id->value, $fields->id->value], [$fields->id->value])));
        $this->assertNull($checks->problem(PaymentsSettings::PLUGIN_USES, PaymentsSettings::noUses()));
        $shape = 'This setting is three lists of payment plugins\' ids: recurringCharges, singlePayments, adminCharges.';
        $this->assertSame($shape, $checks->problem(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [], 'singlePayments' => []]));
        $this->assertSame($shape, $checks->problem(PaymentsSettings::PLUGIN_USES, [...$value([], [], []), 'everything' => []]));
        $this->assertSame($shape, $checks->problem(PaymentsSettings::PLUGIN_USES, [[], [], []]));
        $this->assertSame('The list singlePayments is a list of payment plugins\' ids.', $checks->problem(PaymentsSettings::PLUGIN_USES, $value([], ['a' => $fields->id->value], [])));
        $this->assertSame('The list adminCharges names each plugin once.', $checks->problem(PaymentsSettings::PLUGIN_USES, $value([], [], [$fields->id->value, $fields->id->value])));
        foreach ([$this->unknownId()->value, $off->id->value, $source->id->value, $unfit->id->value] as $refused) {
            $this->assertSame(PaymentPluginUses::NOT_ON, $checks->problem(PaymentsSettings::PLUGIN_USES, $value([], [], [$refused])));
        }
        // Every payment plugin's manifest says how its checkout is shown today, so one that takes no payment
        // at checkout is made here, from another's manifest.
        $noCheckout = $this->withoutCheckout($fields);
        $this->assertSame(PaymentPluginUses::NO_CHECKOUT_REASON, PaymentPluginUses::refusalOf($noCheckout, PaymentPluginUse::RecurringCharges));
        $this->assertSame(PaymentPluginUses::NO_CHECKOUT_REASON, PaymentPluginUses::refusalOf($noCheckout, PaymentPluginUse::SinglePayments));
        $this->assertNull(PaymentPluginUses::refusalOf($noCheckout, PaymentPluginUse::AdminCharges), 'An admin may charge to it.');
        $this->assertSame(PaymentPluginUses::OFF_REASON, PaymentPluginUses::refusalOf($off, PaymentPluginUse::AdminCharges));
        $this->assertSame(PluginAdministration::STATE_LOCK, $checks->firstLockOf(PaymentsSettings::PLUGIN_USES), 'A writer takes the plugins\' state lock first.');
    }

    public function test_the_matrix_is_replaced_whole_by_set_setting_and_a_refused_value_stores_nothing(): void
    {
        $plugin = $this->fakePlugin();
        $off = $this->fakePlugin([], PluginState::Off);
        [, $as] = $this->signedIn([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $uri = '/api/v1/settings/'.PaymentsSettings::PLUGIN_USES;

        $this->callOperationFromRead('PUT', $uri, ['value' => ['recurringCharges' => [$off->id->value], 'singlePayments' => [], 'adminCharges' => []]], $as)->assertStatus(400)
            ->assertJsonPath('error.code', 'malformed')->assertJsonPath('error.fields.value', PaymentPluginUses::NOT_ON);
        $this->assertSame(0, DB::table('settings')->where('name', PaymentsSettings::PLUGIN_USES)->count());
        $this->callOperation('PUT', $uri, ['value' => PaymentsSettings::noUses()], $as)->assertStatus(428);

        $chosen = ['recurringCharges' => [$plugin->id->value], 'singlePayments' => [], 'adminCharges' => [$plugin->id->value]];
        $this->callOperationFromRead('PUT', $uri, ['value' => $chosen], $as)->assertStatus(200)->assertJsonPath('value', $chosen);
    }

    public function test_disable_is_refused_while_a_column_or_the_refunds_of_imported_payments_name_the_plugin_and_allowed_once_none_does(): void
    {
        $plugin = $this->fakePlugin();
        $source = $this->importSource();
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $plugin->id->value]);
        $offered = 'It is offered at checkout; remove it in Payment settings first.';
        $admin = 'An admin may charge to it; set that to No in Payment settings first.';
        $refunds = "It refunds {$source->name()}'s imported payments; choose another in Payment settings first.";

        $refused = $this->switchOff($plugin);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame('stillDependedOn', $refused->code->value);
        foreach ([$offered, $admin, $refunds] as $words) {
            $this->assertStringContainsString($words, $refused->message);
        }

        GivenPaymentPluginUses::remove($this->settings, $plugin, [PaymentPluginUse::RecurringCharges]);
        $this->assertStringContainsString($offered, $this->refusalOf($this->switchOff($plugin)), 'A yes in the other customer column still refuses it.');
        GivenPaymentPluginUses::remove($this->settings, $plugin, [PaymentPluginUse::SinglePayments]);
        $refused = $this->refusalOf($this->switchOff($plugin));
        $this->assertStringNotContainsString($offered, $refused);
        $this->assertStringContainsString($admin, $refused);
        GivenPaymentPluginUses::remove($this->settings, $plugin, [PaymentPluginUse::AdminCharges]);
        $this->assertSame($refunds, trim(substr($this->refusalOf($this->switchOff($plugin)), (int) strpos($this->refusalOf($this->switchOff($plugin)), ':') + 1)));
        $other = $this->fakePlugin();
        GivenPaymentPluginUses::remove($this->settings, $other);
        $this->settings->set(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $other->id->value]);

        $this->assertInstanceOf(InstalledPlugin::class, $this->switchOff($plugin));
    }

    public function test_the_refunds_of_imported_payments_take_only_an_installed_source_and_a_plugin_that_can_refund_charges_made_elsewhere(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $source = $this->importSource();
        $refunds = $this->fakePlugin();
        $refundsOnly = $this->fakePlugin([], PluginState::InUse);
        GivenPaymentPluginUses::remove($this->settings, $refundsOnly);
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsChargesMadeElsewhere));
        $cannot = $this->fakePlugin(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        $off = $this->fakePlugin([], PluginState::Off);

        $this->assertNull($checks->problem(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $refunds->id->value]));
        $this->assertNull($checks->problem(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $refundsOnly->id->value]), 'A plugin that is on refunds with a no in every column.');
        $this->assertNull($checks->problem(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, []), 'A source named by nothing is not refunded here.');
        foreach ([$cannot, $off, $source] as $refused) {
            $this->assertSame(ImportedPaymentsPlugins::CANNOT_REFUND, $checks->problem(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $refused->id->value]));
        }
        $this->assertSame(ImportedPaymentsPlugins::CANNOT_REFUND, $checks->problem(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, [$source->name() => $this->unknownId()->value]));
        $this->assertSame('No import source named Elsewhere is installed.', $checks->problem(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, ['Elsewhere' => $refunds->id->value]));
        $this->assertSame(PluginAdministration::STATE_LOCK, $checks->firstLockOf(PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN));

        [, $as] = $this->signedIn([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $uri = '/api/v1/settings/'.PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN;
        $this->callOperationFromRead('PATCH', $uri, ['patch' => [$source->name() => $refunds->id->value]], $as)->assertStatus(200)->assertJsonPath('value.'.$source->name(), $refunds->id->value);
        $this->callOperationFromRead('PATCH', $uri, ['patch' => [$source->name() => $cannot->id->value]], $as)->assertStatus(400)->assertJsonPath('error.fields.patch', ImportedPaymentsPlugins::CANNOT_REFUND);
        $this->callOperationFromRead('PATCH', $uri, ['patch' => [$source->name() => null]], $as)->assertStatus(200)->assertJsonMissingPath('value.'.$source->name());
    }

    public function test_a_stored_value_that_has_stopped_holding_is_listed_as_waiting(): void
    {
        $plugin = $this->fakePlugin([], PluginState::Off);
        $this->settings->set(PaymentsSettings::PLUGIN_USES, ['recurringCharges' => [], 'singlePayments' => [], 'adminCharges' => [$plugin->id->value]]);

        [, $output] = $this->runCommand('mh:plugins:waiting');
        $this->settings->set(PaymentsSettings::PLUGIN_USES, PaymentsSettings::noUses());
        [, $after] = $this->runCommand('mh:plugins:waiting');

        $this->assertStringContainsString('The setting '.PaymentsSettings::PLUGIN_USES.': '.PaymentPluginUses::NOT_ON, $output);
        $this->assertStringNotContainsString('The setting '.PaymentsSettings::PLUGIN_USES, $after);
    }

    public function test_the_page_s_read_answers_each_row_reason_and_tag_and_is_refused_without_the_permission(): void
    {
        $named = $this->fakePlugin();
        $adminOnly = $this->fakePlugin();
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::RefundsChargesMadeElsewhere));
        $cannot = $this->fakePlugin(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        $off = $this->fakePlugin([], PluginState::Off);
        $source = $this->importSource();
        [, $as] = $this->signedIn([Permission::SystemSettingView, Permission::SystemSettingDelete, Permission::SystemSettingEdit]);
        $chosen = ['recurringCharges' => [$named->id->value], 'singlePayments' => [], 'adminCharges' => [$adminOnly->id->value]];
        $this->callOperationFromRead('PUT', '/api/v1/settings/'.PaymentsSettings::PLUGIN_USES, ['value' => $chosen], $as)->assertStatus(200);
        $this->callOperationFromRead('PATCH', '/api/v1/settings/'.PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, ['patch' => [$source->name() => $named->id->value]], $as)->assertStatus(200);

        $read = $this->callOperation('GET', '/api/v1/paymentSettings', headers: $as)->assertStatus(200);

        $read->assertJsonPath('uses.key', PaymentsSettings::PLUGIN_USES)->assertJsonPath('uses.value', $chosen);
        $this->assertSame($this->callOperation('GET', '/api/v1/settings/'.PaymentsSettings::PLUGIN_USES, headers: $as)->json('etag'), $read->json('uses.etag'), 'The tag a save of the matrix sends.');
        $this->assertSame($this->callOperation('GET', '/api/v1/settings/'.PaymentReportsSettings::IMPORTED_PAYMENTS_PLUGIN, headers: $as)->json('etag'), $read->json('importedPayments.etag'));
        $this->assertIsString($read->json('uses.etag'));
        $rows = array_column((array) $read->json('plugins'), null, 'id');
        $this->assertArrayNotHasKey($off->id->value, $rows, 'A plugin that is off has no row.');
        $this->assertSame([true, null], [$rows[$named->id->value]['recurringCharges']['allowed'], $rows[$named->id->value]['recurringCharges']['reason']]);
        $this->assertSame([false, null], [$rows[$named->id->value]['adminCharges']['allowed'], $rows[$named->id->value]['adminCharges']['reason']]);
        $this->assertSame([false, null], [$rows[$adminOnly->id->value]['singlePayments']['allowed'], $rows[$adminOnly->id->value]['singlePayments']['reason']]);
        $this->assertSame([true, null], [$rows[$adminOnly->id->value]['adminCharges']['allowed'], $rows[$adminOnly->id->value]['adminCharges']['reason']]);
        $this->assertTrue($rows[$named->id->value]['fits']);
        $names = array_column((array) $read->json('plugins'), 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'The rows are in name order.');
        $sources = array_column((array) $read->json('sources'), null, 'name');
        $this->assertSame($named->id->value, $sources[$source->name()]['pluginId']);
        $choices = array_column($sources[$source->name()]['choices'], null, 'id');
        $this->assertSame([true, null], [$choices[$named->id->value]['available'], $choices[$named->id->value]['reason']]);
        $this->assertSame([false, ImportedPaymentsPlugins::NO_REFUND_REASON], [$choices[$cannot->id->value]['available'], $choices[$cannot->id->value]['reason']]);
        $this->assertSame([false, PaymentPluginUses::OFF_REASON], [$choices[$off->id->value]['available'], $choices[$off->id->value]['reason']]);

        $this->callOperation('PUT', '/api/v1/settings/'.PaymentsSettings::PLUGIN_USES, ['value' => PaymentsSettings::noUses()], [...$as, 'If-Match' => (string) $read->json('uses.etag')])->assertStatus(200);
        [, $member] = $this->signedIn();
        $this->callOperation('GET', '/api/v1/paymentSettings', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    /**
     * Switch a plugin off as an admin would, through the service the operation uses.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function switchOff(InstalledPlugin $plugin): InstalledPlugin|Refusal
    {
        return DB::transaction(fn (): InstalledPlugin|Refusal => $this->app->make(PluginAdministration::class)->changeState($this->installed($plugin->name()), PluginState::Off));
    }

    /**
     * The words of a refusal, which must be one.
     *
     * @param  InstalledPlugin|Refusal  $answer  The answer.
     */
    private function refusalOf(InstalledPlugin|Refusal $answer): string
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer->message;
    }

    /**
     * A payment plugin as installed, but with a manifest that says no checkout is shown.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose manifest is copied.
     */
    private function withoutCheckout(InstalledPlugin $plugin): InstalledPlugin
    {
        $class = new \ReflectionClass(PluginManifest::class);
        $manifest = $class->newInstanceWithoutConstructor();
        foreach ($class->getProperties() as $property) {
            $property->setValue($manifest, $property->getName() === 'presents' ? null : $property->getValue($plugin->manifest));
        }

        return new InstalledPlugin($manifest, $plugin->id, $plugin->state, $plugin->recordId, null);
    }

    /**
     * Make a plugin in use stop fitting, as a manifest built for another version of its interface does.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function unfit(InstalledPlugin $plugin): void
    {
        $manifest = $this->folders->root.'/'.$plugin->name().'/manifest.json';
        file_put_contents($manifest, (string) json_encode([...(array) json_decode((string) file_get_contents($manifest), true), 'contractVersion' => '9'], JSON_UNESCAPED_SLASHES));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * Place an import source and install it.
     */
    private function importSource(): InstalledPlugin
    {
        $this->app->instance(HeldRecords::class, new HeldRecords);
        $name = $this->folders->place([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople', 'readsMemberships', 'readsInvoices', 'readsPayments'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root, base_path('tests/Support/Integrations/Plugins')], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);

        return $this->enable($name);
    }
}
