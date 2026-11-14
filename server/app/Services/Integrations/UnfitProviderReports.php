<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Queues\Facts\SystemFaults;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Integrations\InstalledProvider;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Query\Builder;
use Psr\Log\LoggerInterface;

/**
 * The report that a provider an admin gave a state that takes work is handed to nothing because it does
 * not fit (docs/design.md INT-12, SEC-25, OPS-6, LOG-5, QUE-3): one fault while the fact holds, never a
 * line for every lookup.
 *
 * The fact is the registry's: a provider in a state it is handed in that does not fit. It is reported
 * as one line at error, which raises the alert, and that line is the fault's item in the system faults
 * queue for as long as the provider stays so ({@see SystemFaults}). The line names the provider and
 * which reason it is about, and carries {@see SystemFaults::SHOWN_AS}, so the queue shows it as the
 * provider's fault and not as a line of its own. The line is the episode's: it carries the fingerprint
 * of the reason together with the manifest found in the folder and the moment the provider's record last
 * changed, which each acceptance moves. It is written again only when the stored log holds no line about
 * that provider for that episode, so a reason that changes, a manifest edited again at one version and a
 * provider that stops fitting again after an admin accepted it are each reported, and one whose line was
 * purged is reported again. The stored log is asked at most once in {@see CLAIM_SECONDS} for a provider,
 * a reason and a manifest, by every process together, through a claim in the shared cache; the claim is
 * made once the request's transaction has ended, so a rollback takes neither it nor the line.
 */
final readonly class UnfitProviderReports
{
    /** How long one look at the stored log stands for a provider and a reason, in seconds. */
    public const int CLAIM_SECONDS = 600;

    /** The context field of the report that names the provider. */
    public const string PROVIDER = 'unfitProvider';

    /** The context field of the report that names the episode: the reason, the manifest and the record's last change, as one fingerprint. */
    public const string REASON = 'unfitReason';

    /**
     * @param  WorkingStore  $store  Reads the stored log.
     * @param  Repository  $cache  Holds the claims every process shares.
     * @param  AfterTransactions  $after  Waits for the request's transaction to end.
     * @param  LoggerInterface  $log  Where the report is written.
     * @param  ProviderRecords  $records  When the provider's record last changed.
     */
    public function __construct(
        private WorkingStore $store,
        private Repository $cache,
        private AfterTransactions $after,
        private LoggerInterface $log,
        private ProviderRecords $records,
    ) {}

    /**
     * Report a provider whose state takes work and that does not fit, unless it is reported already.
     *
     * @param  InstalledProvider  $provider  The provider, which does not fit.
     */
    public function report(InstalledProvider $provider): void
    {
        $claim = self::fingerprint((string) $provider->unfit."\n".$provider->manifestHash);
        $this->after->run(function () use ($provider, $claim): void {
            if (! $this->cache->add('integrations.unfit.'.$provider->id->value.'.'.$claim, true, self::CLAIM_SECONDS)) {
                return;
            }
            $changedAt = $provider->recordId === null ? '' : (string) $this->records->changedAt($provider->recordId);
            $reason = self::fingerprint((string) $provider->unfit."\n".$provider->manifestHash."\n".$changedAt);
            if ($this->lines($provider->name())->where('context', 'like', '%"'.self::REASON.'":"'.$reason.'"%')->exists()) {
                return;
            }
            $this->log->error('A provider in use is handed to nothing: it does not fit', [
                'provider' => $provider->name(),
                'state' => $provider->state->value,
                'reason' => $provider->unfit,
                SystemFaults::SHOWN_AS => SystemFaults::SHOWN_AS_UNFIT_PROVIDER,
                self::PROVIDER => $provider->name(),
                self::REASON => $reason,
                AlertHandler::ABOUT => 'provider '.$provider->name(),
            ]);
        });
    }

    /**
     * The newest report about a provider, whatever its reason.
     *
     * @param  string  $providerName  The provider's name.
     * @return ?object The line's row, with `public_id` and `at`; null when none is stored.
     */
    public function newest(string $providerName): ?object
    {
        return $this->lines($providerName)->orderByDesc('id')->first(['public_id', 'at']);
    }

    /**
     * The stored reports about a provider.
     *
     * @param  string  $providerName  The provider's name.
     */
    private function lines(string $providerName): Builder
    {
        return $this->store->table(WorkingTable::LogEntries)->where('level', LogLevel::Error->value)
            ->where('context', 'like', '%"'.SystemFaults::SHOWN_AS.'":"'.SystemFaults::SHOWN_AS_UNFIT_PROVIDER.'"%')
            ->where('context', 'like', '%"'.self::PROVIDER.'":"'.addcslashes($providerName, '\\%_').'"%');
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
