<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Settings\StoredSettings;
use App\Support\Audit\Actor;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\ApiTestCase;
use Tests\Support\Samples\OnlyTheSamplePaymentPlugin;

/**
 * The sample set's payouts (docs/design.md PAY-14, PAY-51): on a machine whose registry lists the
 * development payment plugin, as a developer's machine's does, a load pays out the payments taken through
 * a plugin a week at a time on the Wednesday after, each less 2.9% and 30 cents, naming each payment's
 * charge; none is paid out after now, and a second load adds no payout. The test reads the development
 * plugins' folder as a developer's machine does.
 */
final class SamplePayoutsTest extends ApiTestCase
{
    use OnlyTheSamplePaymentPlugin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->offerOnlyTheSamplePaymentPlugin();
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    public function test_a_load_pays_out_each_week_of_plugin_payments_on_the_wednesday_after_less_the_fees_and_a_second_load_adds_none(): void
    {
        $pluginKey = $this->samplePluginKey();
        $payouts = DB::table('payouts')->where('plugin_id', $pluginKey)->where('company_reference', 'like', 'sample-payout-%')->orderByDesc('paid_out_at')->get();
        $this->assertNotEmpty($payouts, 'Eight weeks of payments are paid out.');
        $now = CarbonImmutable::now();
        foreach ($payouts as $payout) {
            $paidOutAt = CarbonImmutable::parse((string) $payout->paid_out_at)->utc();
            $this->assertTrue($paidOutAt->lessThanOrEqualTo($now), 'Nothing is paid out after now.');
            $this->assertSame(CarbonImmutable::WEDNESDAY, $paidOutAt->dayOfWeek);
        }
        $latest = $payouts->first();
        $this->assertNotNull($latest);
        $charges = DB::table('payout_charges')->where('payout_id', $latest->id)->orderBy('position')->pluck('company_reference')->all();
        $this->assertNotEmpty($charges);
        $paymentIds = array_map(static fn (string $charge): string => substr($charge, strlen('sample-charge-')), $charges);
        $amounts = DB::table('payments')->whereIn('public_id', $paymentIds)->pluck('amount')->all();
        $this->assertCount(count($charges), $amounts, 'Each charge is a payment the set took.');
        $fees = array_sum(array_map(static fn (int $amount): int => intdiv($amount * 290 + 5_000, 10_000) + 30, $amounts));
        $this->assertSame([array_sum($amounts), $fees, array_sum($amounts) - $fees], [(int) $latest->gross, (int) $latest->fees, (int) $latest->net]);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(count($payouts), DB::table('payouts')->where('plugin_id', $pluginKey)->where('company_reference', 'like', 'sample-payout-%')->count(), 'A second load adds no payout.');
    }

    /**
     * The development payment plugin's row key.
     */
    private function samplePluginKey(): int
    {
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->manifest->name === 'SamplePayments' && $plugin->recordId !== null) {
                return $plugin->recordId;
            }
        }
        $this->fail('The development payment plugin has no record.');
    }

    /**
     * Do some work as the system.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
