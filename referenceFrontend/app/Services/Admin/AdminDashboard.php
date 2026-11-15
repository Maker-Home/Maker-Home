<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\ApiClient\ApiClient;
use App\ApiClient\BackupStatus;
use App\ApiClient\Health;
use App\ApiClient\ImportRun;
use App\ApiClient\IntegrationKey;
use App\ApiClient\JobQueueItem;
use App\ApiClient\JobQueueItemState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plugin;
use App\ApiClient\PluginState;
use App\ApiClient\RateLimitHit;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\DashboardList;
use App\Support\Admin\DashboardServer;
use App\Support\Admin\PluginPage;

/**
 * The parts of the admin home that need attention or are worth a glance (docs/design.md QUE-1, OPS-4,
 * OPS-12, OPS-36, INT-15, SEC-28, MIG-3): the server and its backups, the plugins with recent faults,
 * the failed jobs, who is over a limit now, the keys gone quiet and the last import. Each part is read
 * only for a person the API says may read it (`readCurrentToken`, the read of who is calling), so a small role's home asks
 * nothing it would be refused and shows nothing it may not see; each part is null for anyone else. A
 * part the API refuses for want of a permission all the same (a role changed since the menu was read)
 * is left out as well; any other refusal is kept, to be shown in the card in the API's words.
 *
 * A part that lists shows the first few and says whether there are more. None shows a total: no list
 * answers how many it holds, and a list is never paged to count it.
 */
final readonly class AdminDashboard
{
    /** How many of a list a card shows. */
    public const int FIRST = 5;

    /** The page of plugins read to find those with faults: as large as a list gives (SEC-48). */
    private const int PLUGIN_PAGE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the API says the person may do.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The server's health and the state of the backups (readHealth, readBackupStatus), for a person who
     * may see the backups.
     *
     * @return ?DashboardServer Null for a person who may not, or whom the API refuses for want of the permission.
     */
    public function server(): ?DashboardServer
    {
        if (! $this->access->holds(PermissionKey::SystemBackupView)) {
            return null;
        }
        $backups = $this->api->readBackupStatus();
        $backupsRefusal = null;
        if ($backups instanceof Refusal) {
            $backupsRefusal = $this->refusals->forPerson($backups, 'readBackupStatus');
            if (self::wantsPermission($backups)) {
                return null;
            }
        }
        $health = $this->api->readHealth();

        return new DashboardServer(
            $health instanceof Health ? $health : null,
            $health instanceof Refusal ? $this->refusals->forPerson($health, 'readHealth') : null,
            $backups instanceof BackupStatus ? $backups : null,
            $backupsRefusal,
        );
    }

    /**
     * The plugins that need a look (listPlugins): each with recent faults, and each in use that does
     * not fit, in the API's name order, the first few of them. The API lists every plugin and has no
     * filter for faults, so one page of the largest size is read and the rest of it passed over; where
     * the API has a page after it, the card says it looked at the first ones only.
     *
     * @return ?DashboardList<Plugin> Null for a person who may not see the plugins.
     */
    public function plugins(): ?DashboardList
    {
        if (! $this->access->holds(PermissionKey::SystemPluginView)) {
            return null;
        }
        $answer = $this->api->listPlugins(null, null, null, self::PLUGIN_PAGE);
        if ($answer instanceof Refusal) {
            return $this->refusedPart($answer, 'listPlugins');
        }
        $needing = array_values(array_filter(
            $answer->items,
            static fn (Plugin $plugin): bool => ($settings = PluginPage::settings($plugin)) !== null && ($settings->recentFaultCount > 0 || ($settings->state === PluginState::InUse && ! $settings->fits)),
        ));

        return DashboardList::of(array_slice($needing, 0, self::FIRST), count($needing) > self::FIRST || $answer->nextCursor !== null);
    }

    /**
     * The first few failed jobs (listJobQueueItems, failed).
     *
     * @return ?DashboardList<JobQueueItem> Null for a person who may not see the jobs.
     */
    public function failedJobs(): ?DashboardList
    {
        if (! $this->access->holds(PermissionKey::SystemJobView)) {
            return null;
        }
        $answer = $this->api->listJobQueueItems(JobQueueItemState::Failed, null, null, self::FIRST);
        if ($answer instanceof Refusal) {
            return $this->refusedPart($answer, 'listJobQueueItems');
        }

        return DashboardList::of($answer->items, $answer->nextCursor !== null);
    }

    /**
     * The first few sources and targets over a limit now (listRateLimitHits).
     *
     * @return ?DashboardList<RateLimitHit> Null for a person who may not see the limits.
     */
    public function overLimits(): ?DashboardList
    {
        if (! $this->access->holds(PermissionKey::SystemRateLimitView)) {
            return null;
        }
        $answer = $this->api->listRateLimitHits(null, null, self::FIRST);
        if ($answer instanceof Refusal) {
            return $this->refusedPart($answer, 'listRateLimitHits');
        }

        return DashboardList::of($answer->items, $answer->nextCursor !== null);
    }

    /**
     * The first few keys that are expected to call and have gone quiet (listIntegrationKeys, quiet).
     *
     * @return ?DashboardList<IntegrationKey> Null for a person who may not see the keys.
     */
    public function quietKeys(): ?DashboardList
    {
        if (! $this->access->holds(PermissionKey::SystemIntegrationKeyView)) {
            return null;
        }
        $answer = $this->api->listIntegrationKeys(true, null, null, null, null, self::FIRST);
        if ($answer instanceof Refusal) {
            return $this->refusedPart($answer, 'listIntegrationKeys');
        }

        return DashboardList::of($answer->items, $answer->nextCursor !== null);
    }

    /**
     * The newest import run (listImportRuns, one), the one item of its list.
     *
     * @return ?DashboardList<ImportRun> Null for a person who may not see the imports.
     */
    public function lastImport(): ?DashboardList
    {
        if (! $this->access->holds(PermissionKey::SystemImportView)) {
            return null;
        }
        $answer = $this->api->listImportRuns(null, null, null, 1);
        if ($answer instanceof Refusal) {
            return $this->refusedPart($answer, 'listImportRuns');
        }

        return DashboardList::of(array_slice($answer->items, 0, 1), $answer->nextCursor !== null);
    }

    /**
     * The import source whose newest run is the last import, by `readPlugin`, where the person may place a
     * record an import could not place and its page says records wait for a person (R575): the home says
     * so in one line and leads to the page. Null otherwise.
     *
     * @param  ?DashboardList<ImportRun>  $lastImport  The last import, as {@see lastImport()} gave it.
     */
    public function importWaiting(?DashboardList $lastImport): ?Plugin
    {
        $run = $lastImport?->items[0] ?? null;
        if ($run === null || ! $this->access->holds(PermissionKey::SystemImportRun)) {
            return null;
        }
        $source = $this->api->readPlugin($run->pluginId);
        if ($source instanceof Refusal) {
            return null;
        }

        return (PluginPage::importRuns($source)->waitingForAPerson ?? 0) > 0 ? $source : null;
    }

    /**
     * A part the API refused: left out for want of a permission, or kept with the refusal in its words.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation refused, for the log.
     * @return ?DashboardList<never> Null where the refusal was for want of a permission.
     */
    private function refusedPart(Refusal $refusal, string $operation): ?DashboardList
    {
        $shown = $this->refusals->forPerson($refusal, $operation);

        return self::wantsPermission($refusal) ? null : DashboardList::refused($shown);
    }

    /**
     * Whether a refusal is for want of a permission.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function wantsPermission(Refusal $refusal): bool
    {
        return $refusal->error->code === RefusalCode::PermissionMissing->value;
    }
}
