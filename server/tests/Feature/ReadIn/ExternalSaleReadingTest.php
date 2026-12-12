<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\Capabilities\PaymentInterface;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Enums\ReadIn\ReadInType;
use App\Jobs\ReadIn\ReadExternalSales;
use App\Models\ReadIn\ExternalSaleRefund;
use App\Services\ReadIn\ExternalSaleReading;
use App\Services\ReadIn\ExternalSales;
use App\Services\ReadIn\ReadInMarks;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\MemoryLogger;

/**
 * The sales taken at a payment company outside this system, read from the payment plugins (docs/design.md
 * PAY-61, PAY-62, SEC-45, P7, P8): the daily job writes each sale a plugin in use reports once, and what
 * more was given back of it when it is read again by the time it changed, however often it runs; it moves
 * each plugin's mark when a period is read whole and leaves it at a refusal; a plugin's fault or slow
 * answer stops its reading alone; it reads nothing while another run is at work; and it asks nothing of a
 * plugin that does not report such sales, or is not in use. A sale read again on another channel keeps its
 * first, with a warning.
 */
final class ExternalSaleReadingTest extends IntegrationsTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'outside-sale-call-secret';

    private FakePaymentGateway $provider;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
        $this->swap(FakePaymentGateway::class, $this->provider);
    }

    public function test_the_job_is_schedulable_and_scheduled_daily(): void
    {
        $this->assertContains(ReadExternalSales::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === ReadExternalSales::key()));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame([], ReadExternalSales::parameters());
    }

    public function test_each_plugin_s_sales_are_written_once_its_mark_moved_and_a_sale_given_back_later_is_read_again_as_a_refund(): void
    {
        $first = $this->payments();
        $second = $this->payments();
        $installed = $this->now();
        $this->provider->externalPayments = [
            $this->sale('sq-read-a', $installed->modify('+1 day'), 1_500),
            $this->sale('sq-read-b', $installed->modify('+9 days'), 2_500),
        ];
        Carbon::setTestNow(Carbon::instance($installed->modify('+10 days')));
        $payments = DB::table('payments')->count();

        $read = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job(ReadExternalSales::key()), fn (): ?array => $this->app->make(ExternalSaleReading::class)->readAll());

        $this->assertIsArray($read);
        ksort($read);
        $expected = [$first->name() => ['sales' => 2, 'refunds' => 0], $second->name() => ['sales' => 2, 'refunds' => 0]];
        ksort($expected);
        $this->assertSame($expected, $read, 'The run answers what it wrote for each plugin.');
        $this->provider->externalPayments = [
            $this->sale('sq-read-a', $installed->modify('+1 day'), 1_500, changedAt: $installed->modify('+10 days +1 hour')),
            $this->sale('sq-read-b', $installed->modify('+9 days'), 2_500, changedAt: $installed->modify('+10 days +1 hour')),
        ];
        Carbon::setTestNow(Carbon::instance($installed->modify('+10 days +2 hours')));
        $this->runJob();

        $marks = $this->app->make(ReadInMarks::class);
        foreach ([$first, $second] as $plugin) {
            $this->assertSame(2, $this->salesOf($plugin), 'Two periods of a week were read, and each sale written once, though the next run was given both again.');
            $this->assertSame(0, $this->refundsOf($plugin), 'A sale given again with nothing more given back writes no refund.');
            $this->assertSame($this->now()->getTimestamp(), $marks->readUntil($this->key($plugin), ReadInType::ExternalPayments)?->getTimestamp(), 'Each plugin has its own mark.');
            $this->assertNull($marks->readUntil($this->key($plugin), ReadInType::Payouts), 'The payouts\' mark is another.');
        }

        $this->provider->externalPayments[0] = $this->sale('sq-read-a', $installed->modify('+1 day'), 1_500, givenBack: 500, changedAt: $installed->modify('+11 days'));
        Carbon::setTestNow(Carbon::instance($installed->modify('+12 days')));
        $this->runJob();
        $this->runJob();

        $sale = $this->app->make(ExternalSales::class)->find($this->key($first), 'sq-read-a');
        $this->assertNotNull($sale);
        $this->assertSame([500], array_map(static fn (ExternalSaleRefund $refund): int => $refund->amount, $this->app->make(ExternalSales::class)->refundsOf($sale)), 'A sale changed after it was read is read again by its change, and what was given back is written once.');
        $this->assertSame($payments, DB::table('payments')->count(), 'Nothing is written to the ledger.');
    }

    public function test_each_sale_is_written_on_the_channel_its_plugin_reports_and_one_that_reports_none_on_register_once_however_often_it_runs(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->externalPayments = [
            $this->sale('sq-channel-register', $installed->modify('+1 day'), 1_000),
            new ExternalPayment('sq-channel-invoice', null, new Money(4_000, 'USD'), null, $installed->modify('+1 day'), 'Front desk', channel: ExternalSaleChannel::Invoice),
        ];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));

        $this->runJob();
        $this->runJob();

        $this->assertSame(
            ['sq-channel-invoice' => 'invoice', 'sq-channel-register' => 'register'],
            DB::table('external_sales')->where('plugin_id', $this->key($plugin))->orderBy('provider_reference')->pluck('channel', 'provider_reference')->all(),
            'Each sale is written once, on the channel its plugin reported, and on register where it reported none.',
        );
    }

    public function test_a_sale_read_again_on_the_other_channel_keeps_its_first_channel_and_says_so(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->externalPayments = [$this->sale('sq-channel-moved', $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $this->runJob();

        $this->provider->externalPayments = [new ExternalPayment('sq-channel-moved', null, new Money(1_000, 'USD'), null, $installed->modify('+1 day'), 'Front desk', changedAt: $installed->modify('+3 days'), channel: ExternalSaleChannel::Invoice)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+4 days')));
        $this->runJob();

        $this->assertSame(['register'], DB::table('external_sales')->where('plugin_id', $this->key($plugin))->pluck('channel')->all(), 'The sale is written once and keeps the channel it was first read on.');
        $warned = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning' && $entry['message'] === 'A sale read again differs from what was written of it, which is kept as it was'));
        $this->assertCount(1, $warned, 'A warning says the sale read again differs.');
        $this->assertSame(['channel'], $warned[0]['context']['values'], 'It names the channel alone.');
    }

    public function test_a_refusal_fault_or_slow_answer_of_one_plugin_stops_its_reading_alone_and_leaves_its_mark(): void
    {
        $failing = $this->payments();
        $working = $this->payments();
        $installed = $this->now();
        $this->provider->externalPayments = [$this->sale('sq-shared', $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $marks = $this->app->make(ReadInMarks::class);

        foreach (['refuse', 'throw', 'slow'] as $how) {
            $this->script->misbehave($failing->name(), 'listExternalPayments', $how);
            $this->runJob();

            $this->assertSame(0, $this->salesOf($failing), "A plugin that does {$how} has nothing written.");
            $this->assertNull($marks->readUntil($this->key($failing), ReadInType::ExternalPayments), "A plugin that does {$how} keeps its mark.");
        }
        $this->assertSame(1, $this->salesOf($working), 'The other plugin is read as ever.');
        $this->assertSame(['threw', 'timedOut'], DB::table('plugin_faults')->where('plugin_id', $failing->recordId)->orderBy('id')->pluck('type')->all());

        $this->script->misbehave($failing->name(), 'listExternalPayments', 'none');
        $this->runJob();
        $this->assertSame(1, $this->salesOf($failing), 'The next run reads the period again.');
    }

    public function test_a_run_reads_nothing_while_another_is_at_work_and_the_next_reads_once_it_ends(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->externalPayments = [$this->sale('sq-claimed', $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [ExternalSaleReading::RUN_LOCK]);

        $this->assertNull($this->app->make(ExternalSaleReading::class)->readAll());
        $this->runJob();

        $this->assertSame(0, $this->salesOf($plugin), 'A run at once with another reads nothing.');
        $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [ExternalSaleReading::RUN_LOCK]);
        $another->disconnect();
        $this->runJob();
        $this->assertSame(1, $this->salesOf($plugin), 'A run lets its lock go when it ends.');
    }

    public function test_a_plugin_that_does_not_report_sales_taken_outside_or_is_not_in_use_is_not_asked(): void
    {
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::ReportsExternalPayments));
        $silent = $this->payments(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        $off = $this->payments(state: PluginState::Off);
        $installed = $this->now();
        $this->provider->externalPayments = [$this->sale('sq-unasked', $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        foreach ([$silent, $off] as $plugin) {
            $this->script->misbehave($plugin->name(), 'listExternalPayments', 'throw');
        }

        $this->runJob();

        $marks = $this->app->make(ReadInMarks::class);
        foreach ([$silent, $off] as $plugin) {
            $this->assertSame(0, $this->salesOf($plugin));
            $this->assertNull($marks->readUntil($this->key($plugin), ReadInType::ExternalPayments));
            $this->assertSame(0, DB::table('plugin_faults')->where('plugin_id', $plugin->recordId)->count(), 'It is never asked.');
        }
    }

    /**
     * Run the daily job once, as the scheduler would.
     */
    private function runJob(): void
    {
        $this->app->call([new ReadExternalSales, 'handle']);
    }

    /**
     * A fake payment plugin of this test's own, put in a state.
     *
     * @param  array<string, mixed>  $changes  What it changes of the fake's manifest.
     * @param  PluginState  $state  Its state.
     */
    private function payments(array $changes = [], PluginState $state = PluginState::InUse): InstalledPlugin
    {
        $name = $this->placePlugin([
            'capability' => Capability::PaymentInterface->value,
            'contractVersion' => PaymentInterface::VERSION,
            'class' => FakePaymentPlugin::class,
            'abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, PaymentAbility::cases()),
            'services' => [ClockInterface::class],
            'presents' => 'fields',
            'checkoutScript' => 'checkout.js',
            'scriptHosts' => [FakePaymentGateway::FIELDS_HOST],
            'frameHosts' => [FakePaymentGateway::FIELDS_HOST],
            'connectHosts' => [FakePaymentGateway::API_HOST],
            ...$changes,
        ]);
        $plugin = $this->enable($name, PluginState::InUse, [FakePaymentPlugin::SECRET_SETTING => self::SECRET]);

        return $state === PluginState::InUse ? $plugin : $this->enable($name, $state);
    }

    /**
     * A sale as the fake's company reports it, in cents of dollars.
     *
     * @param  string  $reference  The company's id for it.
     * @param  \DateTimeImmutable  $at  When it was taken.
     * @param  int  $amount  What was taken.
     * @param  ?int  $givenBack  What was given back of it so far.
     * @param  ?\DateTimeImmutable  $changedAt  When the company last changed it.
     */
    private function sale(string $reference, \DateTimeImmutable $at, int $amount, ?int $givenBack = null, ?\DateTimeImmutable $changedAt = null): ExternalPayment
    {
        return new ExternalPayment($reference, null, new Money($amount, 'USD'), null, $at, 'Front desk', givenBack: $givenBack === null ? null : new Money($givenBack, 'USD'), changedAt: $changedAt);
    }

    /**
     * How many sales of a plugin were read.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function salesOf(InstalledPlugin $plugin): int
    {
        return DB::table('external_sales')->where('plugin_id', $this->key($plugin))->count();
    }

    /**
     * How many refunds of a plugin's sales were read.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function refundsOf(InstalledPlugin $plugin): int
    {
        return DB::table('external_sale_refunds')->join('external_sales', 'external_sales.id', '=', 'external_sale_refunds.external_sale_id')->where('external_sales.plugin_id', $this->key($plugin))->count();
    }

    /**
     * A plugin's row key.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function key(InstalledPlugin $plugin): int
    {
        $this->assertNotNull($plugin->recordId);

        return $plugin->recordId;
    }

    /**
     * The time now, as the test has it.
     */
    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now());
    }
}
