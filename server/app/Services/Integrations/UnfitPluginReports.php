<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\Integrations\PluginState;
use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Tasks\Details\SystemFaults;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\MissingPlugin;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * The report that a plugin that is on is handed to nothing because it does not fit, or its folder is not
 * found (INT-12, SEC-25, OPS-6, LOG-5, QUE-3): one fault while the fact holds, never a line for every
 * lookup.
 *
 * The fact is reported as one line at error, which raises the alert, and that line is the fault's item in
 * the system faults task list for as long as the plugin stays so; it names the plugin and the reason and
 * carries {@see SystemFaults::SHOWN_AS}, so the list shows it as the plugin's fault and not as a line of
 * its own. The line is the episode's: it carries the fingerprint of the reason together with the manifest
 * found in the folder and the moment the plugin's record last changed, and is written again only when the
 * stored log holds no line about that plugin for that episode, so a reason that changes, a manifest
 * edited again, a plugin that stops fitting again after an admin changed its state, and one whose line
 * was purged are each reported. The stored log is asked at most once in {@see CLAIM_SECONDS} for a
 * plugin, a reason and a manifest, by every process together, through a claim in the shared cache made
 * once the request's transaction has ended, so a rollback takes neither it nor the line.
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
     * @param  PluginRecords  $records  When the plugin's record last changed.
     */
    public function __construct(
        private WorkingStore $store,
        private Repository $cache,
        private AfterTransactions $after,
        private LoggerInterface $log,
        private PluginRecords $records,
    ) {}

    /** Report a plugin that is on and does not fit, unless it is reported already. */
    public function report(InstalledPlugin $plugin): void
    {
        $this->reportOnce($plugin->name(), $plugin->id->value, $plugin->state, $plugin->recordId, (string) $plugin->unfit, $plugin->manifestHash, 'A plugin in use is not being used');
    }

    /**
     * Report a plugin that is on whose folder is not found, unless it is reported already: the same fault
     * as one that does not fit, its reason being that its folder is gone.
     */
    public function reportMissing(MissingPlugin $plugin): void
    {
        $this->reportOnce($plugin->name, $plugin->id->value, $plugin->state, $plugin->recordId, MissingPlugin::REASON, '', 'A plugin in use is not being used: its folder is not found');
    }

    /**
     * Write the report of a plugin handed to nothing, once for its episode.
     *
     * @param  ?int  $recordId  Its record; null before it has one.
     * @param  string  $why  Why it is handed to nothing, for an admin.
     * @param  string  $manifestHash  The manifest found in its folder; empty where none is.
     */
    private function reportOnce(string $name, string $pluginId, PluginState $state, ?int $recordId, string $why, string $manifestHash, string $message): void
    {
        $claim = self::fingerprint($why."\n".$manifestHash);
        $this->after->run(function () use ($name, $pluginId, $state, $recordId, $why, $manifestHash, $message, $claim): void {
            if (! $this->cache->add('integrations.unfit.'.$pluginId.'.'.$claim, true, self::CLAIM_SECONDS)) {
                return;
            }
            $changedAt = $recordId === null ? '' : (string) $this->records->changedAt($recordId);
            $reason = self::fingerprint($why."\n".$manifestHash."\n".$changedAt);
            if ($this->lines($name)->where('context', 'like', '%"'.self::REASON.'":"'.$reason.'"%')->exists()) {
                return;
            }
            $this->log->error($message, [
                'plugin' => $name,
                'state' => $state->value,
                'reason' => $why,
                SystemFaults::SHOWN_AS => SystemFaults::SHOWN_AS_UNFIT_PLUGIN,
                self::PLUGIN => $name,
                self::REASON => $reason,
                AlertHandler::ABOUT => 'plugin '.$name,
            ]);
        });
    }

    /**
     * The newest report about a plugin, whatever its reason.
     *
     * @return ?object The line's row, with `id`, `public_id` and `at`; null when none is stored.
     */
    public function newest(string $pluginName): ?object
    {
        return $this->lines($pluginName)->orderByDesc('id')->first(['id', 'public_id', 'at']);
    }

    /** The stored reports about a plugin. */
    private function lines(string $pluginName): Builder
    {
        return $this->store->table(WorkingTable::LogEntries)->where('level', LogLevel::Error->value)
            ->where('context', 'like', '%"'.SystemFaults::SHOWN_AS.'":"'.SystemFaults::SHOWN_AS_UNFIT_PLUGIN.'"%')
            ->where('context', 'like', '%"'.self::PLUGIN.'":"'.addcslashes($pluginName, '\\%_').'"%');
    }

    /** A short fingerprint of a reason and what goes with it, one to a line, which carries nothing of them but which they are. */
    private static function fingerprint(string $reason): string
    {
        return substr(hash('sha256', $reason), 0, 16);
    }
}
