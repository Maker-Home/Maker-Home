<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Queues\Facts\SystemFaults;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Integrations\InstalledPlugin;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * The report that a plugin an admin gave a state that takes work is handed to nothing because it does
 * not fit (docs/design.md INT-12, SEC-25, OPS-6, LOG-5, QUE-3): one fault while the fact holds, never a
 * line for every lookup.
 *
 * The fact is the registry's: a plugin in a state it is handed in that does not fit. It is reported
 * as one line at error, which raises the alert, and that line is the fault's item in the system faults
 * queue for as long as the plugin stays so ({@see SystemFaults}). The line names the plugin and
 * which reason it is about, and carries {@see SystemFaults::SHOWN_AS}, so the queue shows it as the
 * plugin's fault and not as a line of its own. The line is the episode's: it carries the fingerprint
 * of the reason together with the manifest found in the folder and the moment the plugin's record last
 * changed, which each acceptance moves. It is written again only when the stored log holds no line about
 * that plugin for that episode, so a reason that changes, a manifest edited again at one version and a
 * plugin that stops fitting again after an admin accepted it are each reported, and one whose line was
 * purged is reported again. The stored log is asked at most once in {@see CLAIM_SECONDS} for a plugin,
 * a reason and a manifest, by every process together, through a claim in the shared cache; the claim is
 * made once the request's transaction has ended, so a rollback takes neither it nor the line.
 */
final readonly class UnfitPluginReports
{
    /** How long one look at the stored log stands for a plugin and a reason, in seconds. */
    public const int CLAIM_SECONDS = 600;

    /** The context field of the report that names the plugin. */
    public const string PLUGIN = 'unfitPlugin';

    /** The context field of the report that names the episode: the reason, the manifest and the record's last change, as one fingerprint. */
    public const string REASON = 'unfitReason';

    /**
     * @param  WorkingStore  $store  Reads the stored log.
     * @param  Repository  $cache  Holds the claims every process shares.
     * @param  AfterTransactions  $after  Waits for the request's transaction to end.
     * @param  LoggerInterface  $log  Where the report is written.
     * @param  PluginRecords  $records  When the plugin's record last changed.
     */
    public function __construct(
        private WorkingStore $store,
        private Repository $cache,
        private AfterTransactions $after,
        private LoggerInterface $log,
        private PluginRecords $records,
    ) {}

    /**
     * Report a plugin whose state takes work and that does not fit, unless it is reported already.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which does not fit.
     */
    public function report(InstalledPlugin $plugin): void
    {
        $claim = self::fingerprint((string) $plugin->unfit."\n".$plugin->manifestHash);
        $this->after->run(function () use ($plugin, $claim): void {
            if (! $this->cache->add('integrations.unfit.'.$plugin->id->value.'.'.$claim, true, self::CLAIM_SECONDS)) {
                return;
            }
            $changedAt = $plugin->recordId === null ? '' : (string) $this->records->changedAt($plugin->recordId);
            $reason = self::fingerprint((string) $plugin->unfit."\n".$plugin->manifestHash."\n".$changedAt);
            if ($this->lines($plugin->name())->where('context', 'like', '%"'.self::REASON.'":"'.$reason.'"%')->exists()) {
                return;
            }
            $this->log->error('A plugin in use is handed to nothing: it does not fit', [
                'plugin' => $plugin->name(),
                'state' => $plugin->state->value,
                'reason' => $plugin->unfit,
                SystemFaults::SHOWN_AS => SystemFaults::SHOWN_AS_UNFIT_PLUGIN,
                self::PLUGIN => $plugin->name(),
                self::REASON => $reason,
                AlertHandler::ABOUT => 'plugin '.$plugin->name(),
            ]);
        });
    }

    /**
     * The newest report about a plugin, whatever its reason.
     *
     * @param  string  $pluginName  The plugin's name.
     * @return ?object The line's row, with `public_id` and `at`; null when none is stored.
     */
    public function newest(string $pluginName): ?object
    {
        return $this->lines($pluginName)->orderByDesc('id')->first(['public_id', 'at']);
    }

    /**
     * The stored reports about a plugin.
     *
     * @param  string  $pluginName  The plugin's name.
     */
    private function lines(string $pluginName): Builder
    {
        return $this->store->table(WorkingTable::LogEntries)->where('level', LogLevel::Error->value)
            ->where('context', 'like', '%"'.SystemFaults::SHOWN_AS.'":"'.SystemFaults::SHOWN_AS_UNFIT_PLUGIN.'"%')
            ->where('context', 'like', '%"'.self::PLUGIN.'":"'.addcslashes($pluginName, '\\%_').'"%');
    }

    /**
     * A short fingerprint of a reason and what goes with it, which carries nothing of them but which they
     * are.
     *
     * @param  string  $reason  The reason, and what goes with it, one to a line.
     */
    private static function fingerprint(string $reason): string
    {
        return substr(hash('sha256', $reason), 0, 16);
    }
}
