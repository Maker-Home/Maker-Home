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
use App\Models\ReadIn\OutsideSale;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads the sales taken at the payment companies outside this system, such as at their own registers, of
 * every payment plugin in use that reports them (docs/design.md PAY-61 to PAY-63, SEC-45, P8). For each, it
 * reads from its mark up to now a period at a time, each period a page at a time, writes each sale once and
 * what was given back of it since ({@see OutsideSales}), and moves the mark when a period is read whole
 * ({@see ReadInMarks}). A plugin that has never been read whole is read from when it was installed. A
 * refusal of a page leaves the mark where the last whole period put it, so the next run reads that period
 * again from its start; one with code `unavailable` is no error. A fault of a plugin or a slow answer is a
 * refusal of its guard, and stops the reading of that plugin alone: the others are read as ever. One run
 * works at a time: a run holds a named lock while it is at work, released when it ends or when its process
 * dies, and a second run that finds it held reads nothing. Nothing is written to the ledger.
 */
final readonly class OutsideSaleReading
{
    /** The named lock a run holds while it is at work. */
    public const string RUN_LOCK = 'readIn.outsideSaleReading.run';

    /** The longest period asked for at once, in seconds. */
    public const int PERIOD_SECONDS = PayoutReading::PERIOD_SECONDS;

    /** The most payments asked for on one page. */
    public const int PAGE_LIMIT = PayoutReading::PAGE_LIMIT;

    /** The most pages read for one period, so a plugin that never ends a period cannot hold a run. */
    public const int MOST_PAGES = PayoutReading::MOST_PAGES;

    /**
     * @param  PluginRegistry  $registry  The payment plugins.
     * @param  OutsideSales  $sales  Writes each sale once, and what was given back of it.
     * @param  ReadInMarks  $marks  How far each plugin is read.
     * @param  OutsideSalesTable  $table  Whether the sales' tables are there yet.
     * @param  NamedLock  $locks  Keeps a second run out while one is at work.
     * @param  ClockInterface  $clock  Now, the end of what is read.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginRegistry $registry,
        private OutsideSales $sales,
        private ReadInMarks $marks,
        private OutsideSalesTable $table,
        private NamedLock $locks,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The run: read every payment plugin in use that reports the sales taken outside, in the registry's order.
     *
     * @return ?array<string, ?array{sales: int, refunds: int}> How many sales and refunds were written for
     *                                                          each plugin, by its name, or null for one
     *                                                          whose reading stopped at a refusal; null
     *                                                          when another run is at work, or the tables
     *                                                          are not there yet, and nothing was read.
     */
    public function readAll(): ?array
    {
        if (! $this->table->isThere()) {
            $this->log->info('The tables of the sales taken outside are not there yet, so nothing is read');

            return null;
        }
        if (! $this->locks->takeForSession(self::RUN_LOCK, 0)) {
            $this->log->info('Another run of the reading of sales taken outside is at work, so this one reads nothing');

            return null;
        }
        try {
            $read = [];
            foreach ($this->registry->ofCapability(Capability::PaymentInterface, PluginWork::New) as $plugin) {
                if ($plugin->recordId !== null && $plugin->can(PaymentAbility::ReportsOutsidePayments)) {
                    $read[$plugin->name()] = $this->readPlugin($plugin, $plugin->recordId);
                }
            }

            return $read;
        } finally {
            $this->locks->releaseSession(self::RUN_LOCK);
        }
    }

    /**
     * Read one plugin from its mark up to now.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $pluginKey  Its row key.
     * @return ?array{sales: int, refunds: int} How many were written; null where its reading stopped at a refusal.
     */
    private function readPlugin(InstalledPlugin $plugin, int $pluginKey): ?array
    {
        $handed = $this->registry->paymentPlugin($plugin, PluginWork::New);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->stopped($plugin, $handed);

            return null;
        }
        $now = $this->clock->now();
        $from = $this->marks->readUntil($pluginKey, ReadInType::OutsidePayments) ?? $this->installedAt($pluginKey) ?? $now;
        $written = ['sales' => 0, 'refunds' => 0];
        while ($from < $now) {
            $until = min($from->add(new \DateInterval('PT'.self::PERIOD_SECONDS.'S')), $now);
            $period = $this->readPeriod($handed, $pluginKey, $from, $until);
            if ($period instanceof Refusal) {
                $this->stopped($plugin, $period);
                $this->noteWritten($plugin, $written);

                return null;
            }
            $written = ['sales' => $written['sales'] + $period['sales'], 'refunds' => $written['refunds'] + $period['refunds']];
            $this->marks->moveTo($pluginKey, ReadInType::OutsidePayments, $until);
            $from = $until;
        }
        $this->noteWritten($plugin, $written);

        return $written;
    }

    /**
     * Read one period whole, a page at a time, writing each sale once and what was given back of it.
     *
     * @param  GuardedPaymentPlugin  $handed  The plugin, as the registry hands it.
     * @param  int  $pluginKey  Its row key.
     * @param  \DateTimeImmutable  $from  The period's first moment.
     * @param  \DateTimeImmutable  $until  The moment after its last.
     * @return array{sales: int, refunds: int}|Refusal How many were written; the refusal of a page, or one
     *                                                 with code `unavailable` for a period that did not end
     *                                                 in {@see MOST_PAGES} pages.
     */
    private function readPeriod(GuardedPaymentPlugin $handed, int $pluginKey, \DateTimeImmutable $from, \DateTimeImmutable $until): array|Refusal
    {
        $written = ['sales' => 0, 'refunds' => 0];
        $cursor = null;
        for ($pages = 0; $pages < self::MOST_PAGES; $pages++) {
            $page = $handed->readOutsidePayments(new PaymentPeriodRequest($from, $until, new PaymentPageRequest($cursor, self::PAGE_LIMIT)));
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($this->sales->recordAll($pluginKey, $page->payments) as $row) {
                $written[$row instanceof OutsideSale ? 'sales' : 'refunds']++;
            }
            if ($page->nextCursor === null) {
                return $written;
            }
            $cursor = $page->nextCursor;
        }

        return new Refusal(RefusalCode::Unavailable, 'The payment company\'s sales for a period ran to more pages than are read at once.', 'A period ran past '.self::MOST_PAGES.' pages; it is read again from its start.');
    }

    /**
     * When a plugin was installed, where its record says; the start of its first read.
     *
     * @param  int  $pluginKey  Its row key.
     */
    private function installedAt(int $pluginKey): ?\DateTimeImmutable
    {
        return PluginRecord::query()->find($pluginKey)?->created_at->utc()->toDateTimeImmutable();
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
            $this->log->info('A payment plugin\'s sales taken outside could not be read now, so its mark stays and the next run reads them again', $context);

            return;
        }
        $this->log->warning('A payment plugin refused to report its sales taken outside, so its mark stays and the next run reads them again', [...$context, 'words' => $refusal->message]);
    }

    /**
     * Say how many sales and refunds of a plugin a run wrote, where it wrote any.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  array{sales: int, refunds: int}  $written  How many.
     */
    private function noteWritten(InstalledPlugin $plugin, array $written): void
    {
        if ($written['sales'] > 0 || $written['refunds'] > 0) {
            $this->log->info('Sales taken outside read', ['plugin' => $plugin->name(), ...$written]);
        }
    }
}
