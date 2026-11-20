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
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads the payouts of every payment plugin in use that reports them (docs/design.md PAY-14, PAY-51,
 * SEC-45, P8). For each, it reads from its mark up to now a period at a time, each period a page at a
 * time, writes each payout once ({@see Payouts}), and moves the mark when a period is read whole
 * ({@see ReadInMarks}). A plugin that has never been read whole is read from when it was installed. A
 * refusal of a page leaves the mark where the last whole period put it, so the next run reads that period
 * again from its start; one with code `unavailable`, as for a payout still on its way, is no error. A
 * fault of a plugin or a slow answer is a refusal of its guard, and stops the reading of that plugin
 * alone: the others are read as ever. One run works at a time: a run holds a named lock while it is at
 * work, released when it ends or when its process dies, and a second run that finds it held reads nothing.
 * Nothing is written to the ledger.
 */
final readonly class PayoutReading
{
    /** The named lock a run holds while it is at work. */
    public const string RUN_LOCK = 'readIn.payoutReading.run';

    /** The longest period asked for at once, in seconds, so a payout still on its way holds back only its own week. */
    public const int PERIOD_SECONDS = 604_800;

    /** The most payouts asked for on one page. */
    public const int PAGE_LIMIT = 100;

    /** The most pages read for one period, so a plugin that never ends a period cannot hold a run. */
    public const int MOST_PAGES = 1_000;

    /**
     * @param  PluginRegistry  $registry  The payment plugins.
     * @param  Payouts  $payouts  Writes each payout once.
     * @param  ReadInMarks  $marks  How far each plugin is read.
     * @param  NamedLock  $locks  Keeps a second run out while one is at work.
     * @param  ClockInterface  $clock  Now, the end of what is read.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PluginRegistry $registry,
        private Payouts $payouts,
        private ReadInMarks $marks,
        private NamedLock $locks,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * The run: read every payment plugin in use that reports payouts, in the registry's order.
     *
     * @return ?array<string, ?int> How many payouts were written for each plugin, by its name, or null for
     *                              one whose reading stopped at a refusal; null when another run is at
     *                              work, and nothing was read.
     */
    public function readAll(): ?array
    {
        if (! $this->locks->takeForSession(self::RUN_LOCK, 0)) {
            $this->log->info('Another run of the payout reading is at work, so this one reads nothing');

            return null;
        }
        try {
            $read = [];
            foreach ($this->registry->ofCapability(Capability::PaymentInterface, PluginWork::New) as $plugin) {
                if ($plugin->recordId !== null && $plugin->can(PaymentAbility::ReportsSettlements)) {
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
     * @return ?int How many payouts were written; null where its reading stopped at a refusal.
     */
    private function readPlugin(InstalledPlugin $plugin, int $pluginKey): ?int
    {
        $handed = $this->registry->paymentPlugin($plugin, PluginWork::New);
        if (! $handed instanceof GuardedPaymentPlugin) {
            $this->stopped($plugin, $handed);

            return null;
        }
        $now = $this->clock->now();
        $from = $this->marks->readUntil($pluginKey, ReadInType::Payouts) ?? $this->installedAt($pluginKey) ?? $now;
        $written = 0;
        while ($from < $now) {
            $until = min($from->add(new \DateInterval('PT'.self::PERIOD_SECONDS.'S')), $now);
            $period = $this->readPeriod($handed, $pluginKey, $from, $until);
            if ($period instanceof Refusal) {
                $this->stopped($plugin, $period);
                $this->noteWritten($plugin, $written);

                return null;
            }
            $written += $period;
            $this->marks->moveTo($pluginKey, ReadInType::Payouts, $until);
            $from = $until;
        }
        $this->noteWritten($plugin, $written);

        return $written;
    }

    /**
     * Read one period whole, a page at a time, writing each payout once.
     *
     * @param  GuardedPaymentPlugin  $handed  The plugin, as the registry hands it.
     * @param  int  $pluginKey  Its row key.
     * @param  \DateTimeImmutable  $from  The period's first moment.
     * @param  \DateTimeImmutable  $until  The moment after its last.
     * @return int|Refusal How many payouts were written; the refusal of a page, or one with code
     *                     `unavailable` for a period that did not end in {@see MOST_PAGES} pages.
     */
    private function readPeriod(GuardedPaymentPlugin $handed, int $pluginKey, \DateTimeImmutable $from, \DateTimeImmutable $until): int|Refusal
    {
        $written = 0;
        $cursor = null;
        for ($pages = 0; $pages < self::MOST_PAGES; $pages++) {
            $page = $handed->readSettlements(new PaymentPeriodRequest($from, $until, new PaymentPageRequest($cursor, self::PAGE_LIMIT)));
            if ($page instanceof Refusal) {
                return $page;
            }
            foreach ($page->settlements as $settlement) {
                if ($this->payouts->record($pluginKey, $settlement) !== null) {
                    $written++;
                }
            }
            if ($page->nextCursor === null) {
                return $written;
            }
            $cursor = $page->nextCursor;
        }

        return new Refusal(RefusalCode::Unavailable, 'The payment company\'s payouts for a period ran to more pages than are read at once.', 'A period ran past '.self::MOST_PAGES.' pages; it is read again from its start.');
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
     * Say that a plugin's reading stopped at a refusal: at info for one that cannot be asked now, as for a
     * payout still on its way, and at warning for any other, with the plugin's own words for what a person
     * is to do, since nothing else tells an admin that its settings need them.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Refusal  $refusal  Why.
     */
    private function stopped(InstalledPlugin $plugin, Refusal $refusal): void
    {
        $context = ['plugin' => $plugin->name(), 'code' => $refusal->code->value];
        if ($refusal->code === RefusalCode::Unavailable) {
            $this->log->info('A payment plugin\'s payouts could not be read now, so its mark stays and the next run reads them again', $context);

            return;
        }
        $this->log->warning('A payment plugin refused to report its payouts, so its mark stays and the next run reads them again', [...$context, 'words' => $refusal->message]);
    }

    /**
     * Say how many payouts of a plugin a run wrote, where it wrote any.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  int  $written  How many.
     */
    private function noteWritten(InstalledPlugin $plugin, int $written): void
    {
        if ($written > 0) {
            $this->log->info('Payouts read', ['plugin' => $plugin->name(), 'payouts' => $written]);
        }
    }
}
