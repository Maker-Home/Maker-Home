<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PaymentInterface;
use App\Contracts\Capabilities\PaymentTransaction;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PaymentTransactionType;
use App\Enums\Integrations\PluginState;
use App\Enums\ReadIn\ReadInType;
use App\Jobs\ReadIn\ReadProviderTransactions;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\MembershipDays;
use App\Services\ReadIn\ProviderTransactionReading;
use App\Services\ReadIn\ProviderTransactions;
use App\Services\ReadIn\ProviderTransactionsTable;
use App\Services\ReadIn\ReadInMarks;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Memberships\Money;
use App\Support\Scheduling\SchedulableJobs;
use Database\Fixtures\LedgerFixture;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\ConnectionResolverInterface;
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
 * The charges and refunds read one by one from the payment plugins that list them (docs/design.md PAY-14,
 * SEC-45, INT-15, P7, P8): the daily job writes each transaction once however often it runs, a transaction
 * listed on two pages or in two periods once, and keeps a row reported again with other values as it was,
 * with one warning; it reads a plugin that is on whatever the payment settings say, and not one that is off, starts a first read
 * at the day of the earliest payment on the ledger where that is before the plugin was installed, starts
 * again from an earlier payment's day once the ledger holds one, reads at
 * most half a year a run and goes on at the next, leaves the mark at a refused page, stops at one plugin's
 * fault and reads the others, reads nothing while another run is at work or while the migration is
 * pending, and changes nothing of the ledger, a charge, a refund order or a person.
 */
final class ProviderTransactionReadingTest extends IntegrationsTestCase
{
    /** The secret the fake's calls are signed with. */
    private const string SECRET = 'transaction-call-secret';

    private FakePaymentGateway $provider;

    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new FakePaymentGateway;
        $this->swap(FakePaymentGateway::class, $this->provider);
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
    }

    public function test_the_job_is_schedulable_and_scheduled_daily(): void
    {
        $this->assertContains(ReadProviderTransactions::class, $this->app->make(SchedulableJobs::class)->all());
        $events = array_values(array_filter($this->app->make(Schedule::class)->events(), static fn (Event $event): bool => $event->description === ReadProviderTransactions::key()));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events[0]->expression);
        $this->assertSame([], ReadProviderTransactions::parameters());
    }

    public function test_each_transaction_is_written_once_however_often_the_job_runs_and_nothing_else_changes(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->transactions = [
            $this->transaction('tx-charge', PaymentTransactionType::Charge, $installed->modify('+1 day'), 2_500, reference: 'charge.made-here-0001'),
            $this->transaction('tx-refund', PaymentTransactionType::Refund, $installed->modify('+9 days'), 700, 'tx-charge'),
            $this->transaction('tx-credit', PaymentTransactionType::Refund, $installed->modify('+10 days'), 300),
        ];
        Carbon::setTestNow(Carbon::instance($installed->modify('+20 days')));
        $before = $this->untouched();

        $this->runJob();
        $this->runJob();

        $transactions = $this->app->make(ProviderTransactions::class);
        $this->assertSame(3, $transactions->countOf($this->key($plugin)), 'Three periods were read, and each transaction written once.');
        $refund = $transactions->find($this->key($plugin), 'tx-refund');
        $this->assertNotNull($refund);
        $this->assertSame(
            [PaymentTransactionType::Refund, 'tx-charge', 'USD', 700, $installed->modify('+9 days')->getTimestamp()],
            [$refund->type, $refund->charge_provider_reference, $refund->currency, $refund->amount, $refund->happened_at->getTimestamp()],
        );
        $this->assertNull($transactions->find($this->key($plugin), 'tx-credit')?->charge_provider_reference, 'A credit names no charge.');
        $this->assertSame($this->now()->getTimestamp(), $this->app->make(ReadInMarks::class)->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp());
        $this->assertSame($before, $this->untouched(), 'No ledger row, charge, refund order or person changes.');
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $refund->public_id)->where('action', 'created')->count(), 'A transaction is written through the audit path, once.');
    }

    public function test_a_transaction_listed_on_two_pages_of_a_period_is_one_row(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $listed = [];
        for ($index = 0; $index < ProviderTransactionReading::PAGE_LIMIT + 5; $index++) {
            $listed[] = $this->transaction('tx-paged-'.$index, PaymentTransactionType::Charge, $installed->modify('+1 day +'.$index.' seconds'), 1_000);
        }
        $this->provider->transactions = $listed;
        $this->provider->answersWrong['listTransactions'] = 'repeatsAcrossPages';
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));

        $this->runJob();

        $this->assertSame(ProviderTransactionReading::PAGE_LIMIT + 5, $this->app->make(ProviderTransactions::class)->countOf($this->key($plugin)));
        $this->assertSame([], $this->warnings(), 'A transaction listed again as it was is no difference.');
    }

    public function test_a_transaction_listed_in_two_periods_is_one_row(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $boundary = $installed->modify('+'.ProviderTransactionReading::PERIOD_SECONDS.' seconds');
        $this->provider->transactions = [$this->transaction('tx-on-the-boundary', PaymentTransactionType::Charge, $boundary, 1_000)];
        $this->provider->answersWrong['listTransactions'] = 'includesEnd';
        Carbon::setTestNow(Carbon::instance($installed->modify('+10 days')));

        $this->runJob();

        $this->assertSame(1, $this->app->make(ProviderTransactions::class)->countOf($this->key($plugin)), 'Listed at the end of the first week and the start of the second, it is one row.');
        $this->assertSame([], $this->warnings());
    }

    public function test_a_repeat_that_differs_keeps_the_row_as_written_and_warns_once_with_no_amount_or_id(): void
    {
        $plugin = $this->payments();
        $at = $this->now()->modify('-1 day');
        $transactions = $this->app->make(ProviderTransactions::class);
        $this->assertSame(2, $this->record($transactions, $plugin, [
            $this->transaction('tx-first', PaymentTransactionType::Charge, $at, 4_321),
            $this->transaction('tx-second', PaymentTransactionType::Refund, $at, 1_234, 'tx-first'),
        ]));

        $written = $this->record($transactions, $plugin, [
            $this->transaction('tx-first', PaymentTransactionType::Charge, $at, 9_876),
            $this->transaction('tx-second', PaymentTransactionType::Refund, $at->modify('+1 second'), 1_234, 'tx-first'),
            $this->transaction('tx-third', PaymentTransactionType::Charge, $at, 500),
        ]);

        $this->assertSame(1, $written, 'Only the new one is written.');
        $this->assertSame(4_321, $transactions->find($this->key($plugin), 'tx-first')?->amount, 'The row is kept as it was written.');
        $warnings = $this->warnings();
        $this->assertCount(1, $warnings, 'One warning for the page.');
        $this->assertSame(['plugin' => $plugin->name(), 'differed' => 2], $warnings[0]['context']);
        $said = (string) json_encode($warnings);
        foreach (['4321', '9876', '1234', 'tx-first', 'tx-second'] as $detail) {
            $this->assertStringNotContainsString($detail, $said);
        }
    }

    public function test_a_plugin_that_is_on_is_read_whatever_the_payment_settings_say_and_one_that_is_off_or_does_not_list_them_is_not(): void
    {
        // The payment settings give it no yes: it is on for its refunds and its past alone.
        $history = $this->payments(state: PluginState::InUse);
        $off = $this->payments(state: PluginState::Off, marked: false);
        $abilities = array_values(array_filter(PaymentAbility::cases(), static fn (PaymentAbility $ability): bool => $ability !== PaymentAbility::ReportsTransactions));
        $silent = $this->payments(['abilities' => array_map(static fn (PaymentAbility $ability): string => $ability->value, $abilities)], marked: false);
        $installed = $this->now();
        $this->provider->transactions = [$this->transaction('tx-history', PaymentTransactionType::Charge, $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));

        $this->runJob();

        $transactions = $this->app->make(ProviderTransactions::class);
        $marks = $this->app->make(ReadInMarks::class);
        $this->assertSame(1, $transactions->countOf($this->key($history)), 'A plugin that is on is read.');
        foreach ([$off, $silent] as $plugin) {
            $this->assertSame(0, $transactions->countOf($this->key($plugin)));
            $this->assertNull($marks->readUntil($this->key($plugin), ReadInType::Transactions));
        }
    }

    public function test_a_first_read_starts_at_the_day_of_the_earliest_payment_and_a_run_reads_half_a_year_and_the_next_goes_on(): void
    {
        $base = $this->now();
        Carbon::setTestNow(Carbon::instance($base->modify('-400 days')));
        $ledger = $this->app->make(LedgerFixture::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): object => $ledger->pay($ledger->invoice()));
        Carbon::setTestNow(Carbon::instance($base));
        $plugin = $this->payments(marked: false);
        // The earliest payment on the ledger: this test's own, or one another test of the run left earlier.
        $start = $this->app->make(MembershipDays::class)->startOf((string) DB::table('payments')->min('received_on'));
        $this->assertLessThan($base->modify('-399 days')->getTimestamp(), $start->getTimestamp(), 'The earliest payment is before the plugin was installed.');
        $this->provider->transactions = [
            $this->transaction('tx-long-ago', PaymentTransactionType::Charge, $start->modify('+2 hours'), 1_000),
            $this->transaction('tx-lately', PaymentTransactionType::Charge, $base->modify('-1 day'), 1_000),
        ];
        Carbon::setTestNow(Carbon::instance($base->modify('+1 hour')));
        $marks = $this->app->make(ReadInMarks::class);
        $transactions = $this->app->make(ProviderTransactions::class);
        $halfYear = ProviderTransactionReading::MOST_PERIODS * ProviderTransactionReading::PERIOD_SECONDS;

        $this->runJob();

        $this->assertSame($start->getTimestamp() + $halfYear, $marks->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp(), 'The first run read half a year from the start of the earliest payment\'s day.');
        $this->assertNotNull($transactions->find($this->key($plugin), 'tx-long-ago'));
        $this->assertNull($transactions->find($this->key($plugin), 'tx-lately'));
        $this->assertTrue($this->log->has('info', 'A payment plugin\'s transactions were read as far as one run reads, and the next run goes on from there'));

        $this->runJob();
        $this->assertSame($start->getTimestamp() + 2 * $halfYear, $marks->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp(), 'The next run goes on from the mark.');
        for ($runs = 0, $most = $this->runsToNowFrom($start); $runs < $most && ($marks->readUntil($this->key($plugin), ReadInType::Transactions) ?? $start) < $this->now(); $runs++) {
            $this->runJob();
        }

        $this->assertSame($this->now()->getTimestamp(), $marks->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp());
        $this->assertNotNull($transactions->find($this->key($plugin), 'tx-lately'));
    }

    public function test_an_earlier_payment_arriving_on_the_ledger_starts_the_reading_again_from_its_day_and_nothing_is_written_twice(): void
    {
        $plugin = $this->payments(marked: false);
        $installed = $this->installedAt($plugin);
        $days = $this->app->make(MembershipDays::class);
        // Where the reading starts: when it was installed, or the day of a payment another test of the run left earlier.
        $earliest = DB::table('payments')->min('received_on');
        $start = is_string($earliest) ? min($installed, $days->startOf(substr($earliest, 0, 10))) : $installed;
        $marks = $this->app->make(ReadInMarks::class);
        $this->assertTrue($marks->moveTo($this->key($plugin), ReadInType::Transactions, $installed, $start));
        $this->provider->transactions = [$this->transaction('tx-recent', PaymentTransactionType::Charge, $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $transactions = $this->app->make(ProviderTransactions::class);
        $this->runJob();
        $this->assertSame(1, $transactions->countOf($this->key($plugin)));

        $now = $this->now();
        Carbon::setTestNow(Carbon::instance($start->modify('-30 days')));
        $ledger = $this->app->make(LedgerFixture::class);
        $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): object => $ledger->pay($ledger->invoice()));
        Carbon::setTestNow(Carbon::instance($now));
        $earlierDay = $days->startOf(substr((string) DB::table('payments')->min('received_on'), 0, 10));
        $this->assertLessThan($start->getTimestamp(), $earlierDay->getTimestamp());
        $this->provider->transactions[] = $this->transaction('tx-long-ago', PaymentTransactionType::Charge, $earlierDay->modify('+2 hours'), 1_000);

        $this->runJob();

        $this->assertSame($earlierDay->getTimestamp(), $marks->readFrom($this->key($plugin), ReadInType::Transactions)?->getTimestamp(), 'The reading starts again from the earlier payment\'s day.');
        $this->assertNotNull($transactions->find($this->key($plugin), 'tx-long-ago'));
        $this->assertTrue($this->log->has('info', 'The ledger holds a payment from before a payment plugin\'s transactions were read from, so they are read again from its day'));
        for ($runs = 0, $most = $this->runsToNowFrom($earlierDay); $runs < $most && ($marks->readUntil($this->key($plugin), ReadInType::Transactions) ?? $earlierDay) < $this->now(); $runs++) {
            $this->runJob();
        }
        $this->assertSame($this->now()->getTimestamp(), $marks->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp());
        $this->assertSame(2, $transactions->countOf($this->key($plugin)), 'The periods read again write nothing twice.');
        $this->assertSame([], $this->warnings());
    }

    public function test_a_refusal_leaves_the_mark_logged_at_info_when_it_cannot_be_asked_now_and_at_warning_when_an_admin_must_act(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->transactions = [$this->transaction('tx-before', PaymentTransactionType::Charge, $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $this->runJob();
        $marks = $this->app->make(ReadInMarks::class);
        $markedAt = $marks->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp();
        $this->provider->transactions[] = $this->transaction('tx-later', PaymentTransactionType::Charge, $installed->modify('+3 days'), 1_000);
        Carbon::setTestNow(Carbon::instance($installed->modify('+5 days')));
        $transactions = $this->app->make(ProviderTransactions::class);

        foreach (['unavailable' => 'info', 'settingsNeeded' => 'warning'] as $code => $level) {
            $this->provider->answersWrong['listTransactions'] = $code;
            $this->runJob();

            $this->assertSame($markedAt, $marks->readUntil($this->key($plugin), ReadInType::Transactions)?->getTimestamp(), "A refusal {$code} leaves the mark.");
            $entries = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => ($entry['context']['code'] ?? null) === $code));
            $this->assertCount(1, $entries);
            $this->assertSame($level, $entries[0]['level']);
        }
        $this->assertSame('Enter the account\'s secret key in the plugin\'s settings.', $entries[0]['context']['words'], 'The warning carries the plugin\'s words for what to do.');
        $this->assertSame(1, $transactions->countOf($this->key($plugin)));

        unset($this->provider->answersWrong['listTransactions']);
        $this->runJob();
        $this->assertSame(2, $transactions->countOf($this->key($plugin)), 'The next run reads the period again.');
    }

    public function test_a_plugin_s_fault_or_slow_answer_stops_its_reading_alone(): void
    {
        $failing = $this->payments(marked: false);
        $working = $this->payments();
        $installed = $this->now();
        $this->provider->transactions = [$this->transaction('tx-shared', PaymentTransactionType::Charge, $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        $transactions = $this->app->make(ProviderTransactions::class);
        $marks = $this->app->make(ReadInMarks::class);

        foreach (['throw', 'slow'] as $how) {
            $this->script->misbehave($failing->name(), 'listTransactions', $how);
            $this->runJob();

            $this->assertSame(0, $transactions->countOf($this->key($failing)), "A plugin that does {$how} has nothing written.");
            $this->assertNull($marks->readUntil($this->key($failing), ReadInType::Transactions), "A plugin that does {$how} keeps its mark.");
        }
        $this->assertSame(1, $transactions->countOf($this->key($working)), 'The other plugin is read as ever.');
        $this->assertSame(['threw', 'timedOut'], DB::table('plugin_faults')->where('plugin_id', $failing->recordId)->orderBy('id')->pluck('type')->all());
    }

    public function test_a_run_reads_nothing_while_another_is_at_work_and_the_next_reads_once_it_ends(): void
    {
        $plugin = $this->payments();
        $installed = $this->now();
        $this->provider->transactions = [$this->transaction('tx-claimed', PaymentTransactionType::Charge, $installed->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($installed->modify('+2 days')));
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [ProviderTransactionReading::RUN_LOCK]);

        $this->assertNull($this->app->make(ProviderTransactionReading::class)->readAll());
        $this->runJob();

        $transactions = $this->app->make(ProviderTransactions::class);
        $this->assertSame(0, $transactions->countOf($this->key($plugin)), 'A run at once with another reads nothing.');
        $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [ProviderTransactionReading::RUN_LOCK]);
        $another->disconnect();
        $this->runJob();
        $this->assertSame(1, $transactions->countOf($this->key($plugin)), 'A run lets its lock go when it ends.');
    }

    public function test_while_the_migration_is_pending_nothing_is_read(): void
    {
        $this->payments();
        $this->provider->transactions = [$this->transaction('tx-pending', PaymentTransactionType::Charge, $this->now()->modify('+1 day'), 1_000)];
        Carbon::setTestNow(Carbon::instance($this->now()->modify('+2 days')));
        $window = $this->app->make(MigrationWindow::class);

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE provider_transactions');
            });
            $this->tableAsked();

            $this->assertNull($this->app->make(ProviderTransactionReading::class)->readAll());
            $this->assertTrue($this->log->has('info', 'The table of the payment companies\' transactions is not there yet, so nothing is read'));
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * When a plugin was installed, as its row says.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private function installedAt(InstalledPlugin $plugin): \DateTimeImmutable
    {
        return Carbon::parse((string) DB::table('plugins')->where('id', $this->key($plugin))->value('created_at'))->toDateTimeImmutable();
    }

    /**
     * Write a page of transactions as the reading job does, acting as it.
     *
     * @param  ProviderTransactions  $transactions  The writer.
     * @param  InstalledPlugin  $plugin  The plugin that reported them.
     * @param  list<PaymentTransaction>  $page  The page.
     */
    private function record(ProviderTransactions $transactions, InstalledPlugin $plugin, array $page): int
    {
        $key = $this->key($plugin);

        return (int) $this->app->make(ActorContext::class)->actingAs(FakeActorContext::job('queuedJob:'.ReadProviderTransactions::key()), static fn (): int => $transactions->recordAll($key, $page));
    }

    /**
     * Run the daily job once, as the scheduler would.
     */
    private function runJob(): void
    {
        $this->app->call([new ReadProviderTransactions, 'handle']);
    }

    /**
     * How many runs of half a year each reach now from a moment, and one more: the most a reading from
     * there may need. The ledger's earliest payment may be another test's, so the history is as long as
     * the run's database makes it.
     *
     * @param  \DateTimeImmutable  $from  Where the reading starts.
     */
    private function runsToNowFrom(\DateTimeImmutable $from): int
    {
        $halfYear = ProviderTransactionReading::MOST_PERIODS * ProviderTransactionReading::PERIOD_SECONDS;

        return intdiv(max(0, $this->now()->getTimestamp() - $from->getTimestamp()), $halfYear) + 2;
    }

    /**
     * Ask anew whether the table is there: a new guard, and the reading that holds one made again.
     */
    private function tableAsked(): void
    {
        $this->swap(ProviderTransactionsTable::class, new ProviderTransactionsTable($this->app->make(ConnectionResolverInterface::class)));
        $this->app->forgetInstance(ProviderTransactionReading::class);
    }

    /**
     * How many rows the ledger, the charges, the refund orders and the people hold.
     *
     * @return list<int>
     */
    private function untouched(): array
    {
        return array_map(static fn (string $table): int => DB::table($table)->count(), ['payments', 'refunds', 'credits', 'invoices', 'charges', 'refund_orders', 'people']);
    }

    /**
     * The warnings logged.
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}>
     */
    private function warnings(): array
    {
        return array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
    }

    /**
     * A fake payment plugin of this test's own, put in a state.
     *
     * Its mark is set at the moment it was installed, so its first read starts there and not at the day of
     * the earliest payment another test of the run left on the ledger; the test of a first read asks for
     * none.
     *
     * @param  array<string, mixed>  $changes  What it changes of the fake's manifest.
     * @param  PluginState  $state  Its state.
     * @param  bool  $marked  Whether its mark is set at its installation.
     */
    private function payments(array $changes = [], PluginState $state = PluginState::InUse, bool $marked = true): InstalledPlugin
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
        if ($marked) {
            $this->app->make(ReadInMarks::class)->moveTo($this->key($plugin), ReadInType::Transactions, $this->installedAt($plugin));
        }

        return $state === PluginState::InUse ? $plugin : $this->enable($name, $state);
    }

    /**
     * A transaction as the fake's company lists it, in dollars.
     *
     * @param  string  $providerReference  The company's id for it.
     * @param  PaymentTransactionType  $type  Its type.
     * @param  \DateTimeImmutable  $at  When it was made.
     * @param  int  $amount  Its amount, in cents.
     * @param  ?string  $charge  The charge a refund gives back from.
     * @param  ?string  $reference  The system's own id it carries.
     */
    private function transaction(string $providerReference, PaymentTransactionType $type, \DateTimeImmutable $at, int $amount, ?string $charge = null, ?string $reference = null): PaymentTransaction
    {
        return new PaymentTransaction($providerReference, $type, $charge, new Money($amount, 'USD'), $at, $reference);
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
