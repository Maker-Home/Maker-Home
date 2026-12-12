<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentSettlement;
use App\Contracts\Capabilities\PaymentSettlementItem;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginState;
use App\Enums\Payments\PaymentSettlementItemType;
use App\Enums\ReadIn\ReadInType;
use App\Jobs\ReadIn\ReadPayouts;
use App\Models\ReadIn\PayoutItem;
use App\Services\ReadIn\PayoutReading;
use App\Services\ReadIn\Payouts;
use App\Services\ReadIn\ReadInMarks;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Feature\Integrations\IntegrationsTestCase;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Integrations\FakePaymentPlugin;

/**
 * Payouts read from the payment plugins (docs/design.md PAY-14, PAY-51, SEC-45, P7, P8): the daily job
 * writes each payout a plugin in use reports once, with the charges it carried, however often it runs,
 * reads a period a page at a time, moves the plugin's mark when a period is read whole and leaves it at a
 * refused page, stops at one plugin's fault or slow answer and reads the others, reads nothing while
 * another run is at work, asks nothing of a plugin that does not report payouts, and writes nothing to the
 * ledger.
 */
final class PayoutReadingTest extends IntegrationsTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'payout-call-secret';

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
        $this->assertContains(ReadPayouts::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === ReadPayouts::key()));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame([], ReadPayouts::parameters());
    }

    public function test_a_payout_is_written_once_with_its_charges_however_often_the_job_runs_and_nothing_reaches_the_ledger(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->settlements = [
            $this->settlement('po-first', $installed->modify('+1 day'), 10_000, 320, ['ch-a', 'ch-b', 'ch-a'], returned: 1_000, adjustments: -50),
            $this->settlement('po-second', $installed->modify('+9 days'), 2_500, 103, ['ch-c']),
            $this->settlement('po-third', $installed->modify('+16 days'), 4_000, 146, ['ch-d']),
        ];
        Carbon::setTestNow(Carbon::instance($installed->modify('+20 days')));
        $payments = DB::table('payments')->count();
        $refunds = DB::table('refunds')->count();

        $this->runJob();
        $this->runJob();

        $payouts = $this->app->make(Payouts::class);
        $this->assertSame(3, $payouts->countOf($this->key($plugin)), 'Three periods of a week were read, and each payout written once.');
        $first = $payouts->find($this->key($plugin), 'po-first');
        $this->assertNotNull($first);
        $this->assertSame(
            ['USD', 10_000, 1_000, 320, -50, 8_630, $installed->modify('+1 day')->getTimestamp()],
            [$first->currency, $first->gross, $first->returned, $first->fees, $first->adjustments, $first->net, $first->paid_out_at->getTimestamp()],
        );
        $this->assertSame(['ch-a', 'ch-b'], $payouts->chargesOf($first), 'Each charge once, in the plugin\'s order.');
        $this->assertSame($this->now()->getTimestamp(), $this->app->make(ReadInMarks::class)->readUntil($this->key($plugin), ReadInType::Payouts)?->getTimestamp());
        $this->assertSame([$payments, $refunds], [DB::table('payments')->count(), DB::table('refunds')->count()], 'Nothing is written to the ledger.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $first->public_id)->where('action', 'created')->count(), 'A payout is written through the audit path, once.');
    }

    public function test_a_payout_s_items_are_written_with_their_type_amount_and_fee_in_the_plugin_s_order(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->settlements = [new PaymentSettlement('po-items', $installed->modify('+1 day'), new Money(3_000, 'USD'), new Money(90, 'USD'), new Money(2_410, 'USD'), [], new Money(500, 'USD'), null, [
            new PaymentSettlementItem(PaymentSettlementItemType::Payment, 'ch-items', new Money(3_000, 'USD'), new Money(90, 'USD')),
            new PaymentSettlementItem(PaymentSettlementItemType::Refund, 're-items', new Money(-500, 'USD'), new Money(0, 'USD')),
        ])];
        Carbon::setTestNow(Carbon::instance($installed->modify('+3 days')));

        $this->runJob();

        $payouts = $this->app->make(Payouts::class);
        $payout = $payouts->find($this->key($plugin), 'po-items');
        $this->assertNotNull($payout);
        $this->assertSame([['payment', 'ch-items', 3_000, 90], ['refund', 're-items', -500, 0]], array_map(static fn (PayoutItem $item): array => [$item->type->value, $item->provider_reference, $item->amount, $item->fee], $payouts->itemsOf($payout)));
        $this->assertSame(['ch-items'], $payouts->chargesOf($payout), 'A payment among the items is a charge the payout carried.');
    }

    public function test_a_period_is_read_a_page_at_a_time_and_a_page_refused_part_way_reads_it_again_each_payout_once(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $settlements = [];
        for ($index = 0; $index < PayoutReading::PAGE_LIMIT + 3; $index++) {
            $settlements[] = $this->settlement('po-paged-'.$index, $installed->modify('+1 day +'.$index.' seconds'), 1_000, 59, []);
        }
        $this->provider->settlements = $settlements;
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $this->provider->answersWrong['listSettlements'] = 'unavailableAfterFirstPage';
        $this->runJob();
        $payouts = $this->app->make(Payouts::class);
        $this->assertSame(PayoutReading::PAGE_LIMIT, $payouts->countOf($this->key($plugin)), 'The first page is written.');
        $this->assertNull($this->app->make(ReadInMarks::class)->readUntil($this->key($plugin), ReadInType::Payouts), 'A period not read whole moves no mark.');
        unset($this->provider->answersWrong['listSettlements']);

        $this->runJob();

        $this->assertSame(PayoutReading::PAGE_LIMIT + 3, $payouts->countOf($this->key($plugin)), 'The period is read again, and the first page is not written twice.');
        $this->assertNotNull($payouts->find($this->key($plugin), 'po-paged-'.(PayoutReading::PAGE_LIMIT + 2)), 'The second page was read.');
    }

    public function test_a_refused_page_leaves_the_mark_and_the_next_run_reads_the_period_again(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->settlements = [$this->settlement('po-before', $installed->modify('+1 day'), 1_000, 59, ['ch-before'])];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $this->runJob();
        $marks = $this->app->make(ReadInMarks::class);
        $markedAt = $marks->readUntil($this->key($plugin), ReadInType::Payouts);
        $this->assertSame($this->now()->getTimestamp(), $markedAt?->getTimestamp());

        $this->provider->settlements[] = $this->settlement('po-on-its-way', $installed->modify('+3 days'), 2_000, 88, ['ch-later']);
        $this->provider->answersWrong['listSettlements'] = 'unavailable';
        Carbon::setTestNow(Carbon::instance($installed->modify('+5 days')));
        $this->runJob();

        $payouts = $this->app->make(Payouts::class);
        $this->assertSame(1, $payouts->countOf($this->key($plugin)));
        $this->assertSame($markedAt->getTimestamp(), $marks->readUntil($this->key($plugin), ReadInType::Payouts)?->getTimestamp(), 'A refused page leaves the mark.');

        unset($this->provider->answersWrong['listSettlements']);
        $this->runJob();

        $this->assertSame(2, $payouts->countOf($this->key($plugin)), 'The next run reads the period again.');
        $this->assertSame($this->now()->getTimestamp(), $marks->readUntil($this->key($plugin), ReadInType::Payouts)?->getTimestamp());
    }

    public function test_a_plugin_s_fault_or_slow_answer_stops_its_reading_alone(): void
    {
        $failing = $this->payments();
        $working = $this->payments();
        $installed = $this->now();
        $this->provider->settlements = [$this->settlement('po-shared', $installed->modify('+1 day'), 1_000, 59, ['ch-shared'])];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $payouts = $this->app->make(Payouts::class);
        $marks = $this->app->make(ReadInMarks::class);

        foreach (['throw', 'slow'] as $how) {
            $this->script->misbehave($failing->name(), 'listSettlements', $how);
            $this->runJob();

            $this->assertSame(0, $payouts->countOf($this->key($failing)), "A plugin that does {$how} has nothing written.");
            $this->assertNull($marks->readUntil($this->key($failing), ReadInType::Payouts), "A plugin that does {$how} keeps its mark.");
        }
        $this->assertSame(1, $payouts->countOf($this->key($working)), 'The other plugin is read as ever.');
        $this->assertSame(['threw', 'timedOut'], DB::table('plugin_faults')->where('plugin_id', $failing->recordId)->orderBy('id')->pluck('type')->all());
    }

    public function test_a_run_reads_nothing_while_another_is_at_work_and_the_next_reads_once_it_ends(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->settlements = [$this->settlement('po-claimed', $installed->modify('+1 day'), 1_000, 59, [])];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [PayoutReading::RUN_LOCK]);

        $this->assertNull($this->app->make(PayoutReading::class)->readAll());
        $this->runJob();

        $payouts = $this->app->make(Payouts::class);
        $this->assertSame(0, $payouts->countOf($this->key($plugin)), 'A run at once with another reads nothing.');
        $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [PayoutReading::RUN_LOCK]);
        $another->disconnect();
        $this->runJob();
        $this->assertSame(1, $payouts->countOf($this->key($plugin)), 'A run lets its lock go when it ends.');
    }

    public function test_a_plugin_that_does_not_report_payouts_or_is_not_in_use_is_not_read(): void
    {
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::ReportsSettlements));
        $silent = $this->payments(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)]);
        $off = $this->payments(state: PluginState::Off);
        $installed = $this->now();
        $this->provider->settlements = [$this->settlement('po-unasked', $installed->modify('+1 day'), 1_000, 59, [])];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));

        $this->runJob();

        $payouts = $this->app->make(Payouts::class);
        $marks = $this->app->make(ReadInMarks::class);
        foreach ([$silent, $off] as $plugin) {
            $this->assertSame(0, $payouts->countOf($this->key($plugin)));
            $this->assertNull($marks->readUntil($this->key($plugin), ReadInType::Payouts));
        }
    }

    /**
     * Run the daily job once, as the scheduler would.
     */
    private function runJob(): void
    {
        $this->app->call([new ReadPayouts, 'handle']);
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
     * A payout as the fake's company reports it, in dollars.
     *
     * @param  string  $reference  The company's id for it.
     * @param  \DateTimeImmutable  $paidOutAt  When it was paid out.
     * @param  int  $gross  What its charges came to, in cents.
     * @param  int  $fees  Its fees, in cents.
     * @param  list<string>  $charges  The company's ids for its charges.
     * @param  int  $returned  What it took back, in cents.
     * @param  int  $adjustments  Any other change, in cents.
     */
    private function settlement(string $reference, \DateTimeImmutable $paidOutAt, int $gross, int $fees, array $charges, int $returned = 0, int $adjustments = 0): PaymentSettlement
    {
        return new PaymentSettlement(
            $reference,
            $paidOutAt,
            new Money($gross, 'USD'),
            new Money($fees, 'USD'),
            new Money($gross - $returned - $fees + $adjustments, 'USD'),
            $charges,
            $returned === 0 ? null : new Money($returned, 'USD'),
            $adjustments === 0 ? null : new Money($adjustments, 'USD'),
        );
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
