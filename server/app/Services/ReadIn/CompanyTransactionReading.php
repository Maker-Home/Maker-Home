<?php

declare(strict_types=1);

namespace App\Services\ReadIn;

use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\Integrations\PluginWork;
use App\Enums\ReadIn\ReadInType;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Payment;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads the charges and refunds, one by one, of every payment plugin that reports them (docs/design.md
 * PAY-14, SEC-45, INT-15, P8), so the ledger can be set beside each payment company's own list where the
 * company reports no payout. A read is a question about the past, so a plugin kept for history alone is
 * read as well as one in use. For each, it reads from its mark up to now a period at a time, each period a
 * page at a time, writes each transaction once ({@see CompanyTransactions}), and moves the mark when a
 * period is read whole ({@see ReadInMarks}). A transaction listed on two pages of a period is counted once.
 *
 * A plugin never read whole is read from the earlier of when it was installed and the start, in the
 * organization's time zone, of the day of the earliest payment on the ledger, so the whole history the
 * ledger could hold is compared. Its mark keeps the moment it was read from beside the moment it is read
 * to. Where the ledger comes to hold an earlier payment, as one brought in later with an earlier day, the
 * next run starts the reading again from that earlier day's start; a period read again writes nothing
 * twice, since a transaction is written once. A run reads at most {@see MOST_PERIODS} periods of a plugin, and the next
 * run goes on from its mark. A refusal of a page leaves the mark where the last whole period put it, so the
 * next run reads that period again from its start; one with code `unavailable`, as for a period whose
 * payments have not settled, is no error. A fault of a plugin or a slow answer is a refusal of its guard,
 * and stops the reading of that plugin alone. One run works at a time: a run holds a named lock while it is
 * at work, released when it ends or when its process dies, and a second run that finds it held reads
 * nothing. Until the table's migration has run, nothing is read. Nothing is written to the ledger.
 */
final readonly class CompanyTransactionReading
{
    /** The named lock a run holds while it is at work. */
    public const string RUN_LOCK = 'readIn.companyTransactionReading.run';

    /** The longest period asked for at once, in seconds. */
    public const int PERIOD_SECONDS = PayoutReading::PERIOD_SECONDS;

    /** The most transactions asked for on one page. */
    public const int PAGE_LIMIT = PayoutReading::PAGE_LIMIT;

    /** The most pages read for one period, so a plugin that never ends a period cannot hold a run. */
    public const int MOST_PAGES = PayoutReading::MOST_PAGES;

    /** The most periods of one plugin a run reads: half a year, so a first read of a long history is spread over runs. */
    public const int MOST_PERIODS = 26;

    /**
     * @param  PluginRegistry  $registry  The payment plugins.
     * @param  CompanyTransactions  $transactions  Writes each transaction once.
     * @param  ReadInMarks  $marks  How far each plugin is read.
     * @param  CompanyTransactionsTable  $table  Whether the table is there yet.
     * @param  MembershipDays  $days  The start of a day in the organization's time zone.
     * @param  NamedLock  $locks  Keeps a second run out while one is at work.
     * @param  ClockInterface  $clock  Now, the end of what is read.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginRegistry $registry,
        private CompanyTransactions $transactions,
        private ReadInMarks $marks,
        private CompanyTransactionsTable $table,
        private MembershipDays $days,
        private NamedLock $locks,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The run: read every payment plugin handed for the past that reports its transactions, in the
     * registry's order.
     *
     * @return ?array<string, ?int> How many transactions were written for each plugin, by its name, or null
     *                              for one whose reading stopped at a refusal; null when another run is at
     *                              work, or the table is not there yet, and nothing was read.
     */
    public function readAll(): ?array
    {
        if (! $this->table->isThere()) {
            $this->log->info('The table of the payment companies\' transactions is not there yet, so nothing is read');

            return null;
        }
        if (! $this->locks->takeForSession(self::RUN_LOCK, 0)) {
            $this->log->info('Another run of the reading of the payment companies\' transactions is at work, so this one reads nothing');

            return null;
        }
        try {
            $read = [];
            foreach ($this->registry->ofCapability(Capability::PaymentInterface, PluginWork::Past) as $plugin) {
                if ($plugin->recordId !== null && $plugin->can(PaymentAbility::ReportsTransactions)) {
                    $read[$plugin->name()] = $this->readPlugin($plugin, $plugin->recordId);
                }
            }

            return $read;
        } finally {
            $this->locks->releaseSession(self::RUN_LOCK);
        }
    }

    /**
     * Read one plugin from its mark up to now, or as far as the periods a run reads.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $pluginKey  Its row key.
     * @return ?int How many transactions were written; null where its reading stopped at a refusal.
     */
    private function readPlugin(InstalledPlugin $plugin, int $pluginKey): ?int
    {
        $handed = $this->registry->paymentPlugin($plugin, PluginWork::Past);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->stopped($plugin, $handed);

            return null;
        }
        $now = $this->clock->now();
        [$from, $readFrom] = $this->startOf($plugin, $pluginKey, $now);
        $written = 0;
        for ($periods = 0; $from < $now; $periods++) {
            if ($periods === self::MOST_PERIODS) {
                $this->log->info('A payment plugin\'s transactions were read as far as one run reads, and the next run goes on from there', ['plugin' => $plugin->name(), 'periods' => $periods]);
                break;
            }
            $until = min($from->add(new \DateInterval('PT'.self::PERIOD_SECONDS.'S')), $now);
            $period = $this->readPeriod($handed, $pluginKey, $from, $until);
            if ($period instanceof Refusal) {
                $this->stopped($plugin, $period);
                $this->noteWritten($plugin, $written);

                return null;
            }
            $written += $period;
            $this->marks->moveTo($pluginKey, ReadInType::Transactions, $until, $readFrom);
            $from = $until;
        }
        $this->noteWritten($plugin, $written);

        return $written;
    }

    /**
     * Read one period whole, a page at a time, writing each transaction once, and a transaction listed on
     * two of its pages once.
     *
     * @param  GuardedPaymentPlugin  $handed  The plugin, as the registry hands it.
     * @param  int  $pluginKey  Its row key.
     * @param  \DateTimeImmutable  $from  The period's first moment.
     * @param  \DateTimeImmutable  $until  The moment after its last.
     * @return int|Refusal How many were written; the refusal of a page, or one with code `unavailable` for
     *                     a period that did not end in {@see MOST_PAGES} pages.
     */
    private function readPeriod(GuardedPaymentPlugin $handed, int $pluginKey, \DateTimeImmutable $from, \DateTimeImmutable $until): int|Refusal
    {
        $written = 0;
        $seen = [];
        $cursor = null;
        for ($pages = 0; $pages < self::MOST_PAGES; $pages++) {
            $page = $handed->readTransactions(new PaymentPeriodRequest($from, $until, new PaymentPageRequest($cursor, self::PAGE_LIMIT)));
            if ($page instanceof Refusal) {
                return $page;
            }
            $unseen = [];
            foreach ($page->transactions as $transaction) {
                if (! isset($seen[$transaction->companyReference])) {
                    $seen[$transaction->companyReference] = true;
                    $unseen[] = $transaction;
                }
            }
            $written += $this->transactions->recordAll($pluginKey, $unseen);
            if ($page->nextCursor === null) {
                return $written;
            }
            $cursor = $page->nextCursor;
        }

        return new Refusal(RefusalCode::Unavailable, 'The payment company\'s transactions for a period ran to more pages than are read at once.', 'A period ran past '.self::MOST_PAGES.' pages; it is read again from its start.');
    }

    /**
     * Where a run of a plugin's reading starts, and the moment its reading started from: for a first read,
     * where every read of it could start ({@see earliestFrom()}), or now where nothing is known; for a
     * plugin read before, its mark, or that earlier moment where it is before the one its reading started
     * from, and the mark goes back to it.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $pluginKey  Its row key.
     * @param  \DateTimeImmutable  $now  The time now.
     * @return array{0: \DateTimeImmutable, 1: ?\DateTimeImmutable} Where the run starts, and the moment its
     *                                                              reading started from; null where its
     *                                                              mark keeps none.
     */
    private function startOf(InstalledPlugin $plugin, int $pluginKey, \DateTimeImmutable $now): array
    {
        $earliest = $this->earliestFrom($pluginKey);
        $readUntil = $this->marks->readUntil($pluginKey, ReadInType::Transactions);
        if ($readUntil === null) {
            $from = $earliest ?? $now;

            return [$from, $from];
        }
        $readFrom = $this->marks->readFrom($pluginKey, ReadInType::Transactions);
        if ($earliest !== null && $readFrom !== null && $earliest < $readFrom && $this->marks->startAgainFrom($pluginKey, ReadInType::Transactions, $earliest)) {
            $this->log->info('The ledger holds a payment from before a payment plugin\'s transactions were read from, so they are read again from its day', ['plugin' => $plugin->name()]);

            return [min($earliest, $readUntil), $earliest];
        }

        return [$readUntil, $readFrom];
    }

    /**
     * Where every read of a plugin could start: the earlier of when it was installed and the start of the
     * day of the earliest payment on the ledger, in the organization's time zone; null where neither is
     * known.
     *
     * @param  int  $pluginKey  Its row key.
     */
    private function earliestFrom(int $pluginKey): ?\DateTimeImmutable
    {
        $installed = PluginRecord::query()->find($pluginKey)?->created_at->utc()->toDateTimeImmutable();
        $earliest = Payment::query()->min('received_on');
        $earliestDay = is_string($earliest) ? $this->days->startOf(substr($earliest, 0, 10))->setTimezone(new \DateTimeZone('UTC')) : null;
        if ($installed === null || $earliestDay === null) {
            return $installed ?? $earliestDay;
        }

        return min($installed, $earliestDay);
    }

    /**
     * Say that a plugin's reading stopped at a refusal: at info for one that cannot be asked now, and at
     * warning for any other, with the plugin's own words for what a person is to do, since nothing else
     * tells an admin that its settings need them.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Refusal  $refusal  Why.
     */
    private function stopped(InstalledPlugin $plugin, Refusal $refusal): void
    {
        $context = ['plugin' => $plugin->name(), 'code' => $refusal->code->value];
        if ($refusal->code === RefusalCode::Unavailable) {
            $this->log->info('A payment plugin\'s transactions could not be read now, so its mark stays and the next run reads them again', $context);

            return;
        }
        $this->log->warning('A payment plugin refused to report its transactions, so its mark stays and the next run reads them again', [...$context, 'words' => $refusal->message]);
    }

    /**
     * Say how many transactions of a plugin a run wrote, where it wrote any.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $written  How many.
     */
    private function noteWritten(InstalledPlugin $plugin, int $written): void
    {
        if ($written > 0) {
            $this->log->info('Payment company transactions read', ['plugin' => $plugin->name(), 'transactions' => $written]);
        }
    }
}
