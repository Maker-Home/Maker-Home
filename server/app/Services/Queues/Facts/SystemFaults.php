<?php

declare(strict_types=1);

namespace App\Services\Queues\Facts;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Enums\Queues\QueueRecordKind;
use App\Enums\System\LogLevel;
use App\Enums\WorkingTable;
use App\Services\Audit\WorkingStore;
use App\Services\Integrations\ProviderFaults;
use App\Support\JobQueue\QueuedJobFacts;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Queues\QueueSettingNames;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The items of the system faults queue (docs/design.md QUE-3, LOG-5, OPS-36, R40), read from what each
 * part already records:
 *
 * - a job that failed for good, while its row is in Laravel's `failed_jobs`: it leaves when it is tried
 *   again;
 * - a delivery of a hook that failed, while it stands failed: it leaves when it is replayed;
 * - a provider's fault, and a line of the stored log at error, each of which has no fact that changes
 *   afterwards, so each leaves by age, after the hours a setting gives (R40). The error line a fault
 *   logs names the fault, and is left out, so a fault shows once.
 *
 * A job held too long by a worker, a backup that failed and a backup gone stale are each reported by
 * their part's watch as an error in the stored log, and reach the queue that way. A line of the stored
 * log has no public id, so its item's id is made from its row key under a key of this part's own: the
 * same line always has the same id, and nobody can work a row key out of it.
 */
final readonly class SystemFaults implements QueueReader
{
    /** The derived key that makes an id for a line of the stored log. */
    public const string ID_PURPOSE_NAME = 'queueItemIds';

    /**
     * @param  WorkingStore  $store  Reads the working tables the faults are in.
     * @param  SettingsReader  $settings  How long a fault without a changing fact stays.
     * @param  Keyring  $keyring  The key an id of a log line is made under.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private WorkingStore $store,
        private SettingsReader $settings,
        private Keyring $keyring,
        private ClockInterface $clock,
    ) {}

    /**
     * Every fault in the queue now.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $since = CarbonImmutable::instance($this->clock->now())->utc()->subHours(max(1, $this->settings->integer(QueueSettingNames::FAULT_HOURS)));

        return [...$this->failedJobs(), ...$this->failedDeliveries(), ...$this->providerFaults($since), ...$this->loggedErrors($since)];
    }

    /**
     * The id of a line of the stored log as an item gives it.
     *
     * @param  int  $rowKey  The line's row key.
     */
    public function logEntryId(int $rowKey): PublicId
    {
        $key = $this->keyring->derivedKey(new KeyPurpose(self::ID_PURPOSE_NAME, 1));

        return PublicId::fromBits(substr(hash_hmac('sha256', 'logEntry:'.$rowKey, $key, true), 0, 16));
    }

    /**
     * The jobs that failed for good and carry the queue's facts.
     *
     * @return list<QueueFact>
     */
    private function failedJobs(): array
    {
        $facts = [];
        foreach ($this->store->table(WorkingTable::FailedJobs)->where('payload', 'like', '%'.QueuedJobFacts::opening().'%')->orderBy('id')->get(['payload', 'failed_at']) as $row) {
            $payload = json_decode((string) $row->payload, true);
            $job = is_array($payload) ? QueuedJobFacts::fromPayload($payload) : null;
            $id = $job === null ? null : PublicId::fromText($job->id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::JobQueueItem, $id, null, CarbonImmutable::parse((string) $row->failed_at, 'UTC')->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The deliveries of hooks that stand failed.
     *
     * @return list<QueueFact>
     */
    private function failedDeliveries(): array
    {
        $facts = [];
        $rows = $this->store->table(WorkingTable::HookDeliveries)->where('state', WebhookDeliveryState::Failed->value)
            ->orderBy('id')->get(['public_id', 'last_attempt_at', 'updated_at']);
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) $row->public_id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::WebhookDelivery, $id, null, CarbonImmutable::parse((string) ($row->last_attempt_at ?? $row->updated_at))->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The providers' faults since a moment.
     *
     * @param  CarbonImmutable  $since  The oldest a fault may be.
     * @return list<QueueFact>
     */
    private function providerFaults(CarbonImmutable $since): array
    {
        $facts = [];
        $rows = $this->store->table(WorkingTable::ProviderFaults)->where('occurred_at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->orderBy('id')->get(['public_id', 'occurred_at']);
        foreach ($rows as $row) {
            $id = PublicId::fromText((string) $row->public_id);
            if ($id instanceof PublicId) {
                $facts[] = new QueueFact(QueueRecordKind::ProviderFault, $id, null, CarbonImmutable::parse((string) $row->occurred_at)->toDateTimeImmutable());
            }
        }

        return $facts;
    }

    /**
     * The lines of the stored log at error since a moment.
     *
     * @param  CarbonImmutable  $since  The oldest a line may be.
     * @return list<QueueFact>
     */
    private function loggedErrors(CarbonImmutable $since): array
    {
        $facts = [];
        $rows = $this->store->table(WorkingTable::LogEntries)->where('level', LogLevel::Error->value)
            ->where('at', '>', $since->format('Y-m-d H:i:s.uP'))
            ->where('context', 'not like', '%"'.ProviderFaults::LOGGED_FAULT_ID.'":%')
            ->orderBy('id')->get(['id', 'at']);
        foreach ($rows as $row) {
            $facts[] = new QueueFact(QueueRecordKind::LogEntry, $this->logEntryId((int) $row->id), null, CarbonImmutable::parse((string) $row->at)->toDateTimeImmutable());
        }

        return $facts;
    }
}
