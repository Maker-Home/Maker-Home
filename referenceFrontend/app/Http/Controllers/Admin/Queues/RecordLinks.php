<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueRecordKind;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Where a queue item leads (docs/design.md QUE-2, W-62 step 2): the screen on which the record its fact
 * is about is seen and fixed, offered only to a person who holds the permission that screen's operation
 * asks for. A person leads to their page; a key to the key's page; a webhook delivery to its page; a
 * line of the stored log to that line by its own id (R107), or to Backups where the item says it is the
 * backup watch's report of a stale backup; an item of the job queue to the job queue, since it is a job
 * that failed or one a worker holds too long; a failed run of a scheduled job to the failed runs; a
 * provider's fault to that provider's page, where the item names it, and otherwise to the providers;
 * an item of the security events to its own page, which reads it by its id. The one map from a kind of
 * record to its screen is here.
 */
final readonly class RecordLinks
{
    /** What each kind of record leads to: the route, the permission it is offered for, and what the link says. */
    private const array SCREENS = [
        'integrationKey' => ['admin.keys.show', PermissionKey::SystemIntegrationKeyView, 'The key'],
        'webhookDelivery' => ['admin.webhookDeliveries.show', PermissionKey::SystemWebhookDeliveryView, 'The delivery'],
        'logEntry' => ['admin.log', PermissionKey::SystemLogView, 'The log line'],
        'staleBackup' => ['admin.backups', PermissionKey::SystemBackupView, 'The backups'],
        'jobQueueItem' => ['admin.jobs.queue', PermissionKey::SystemJobView, 'The job queue'],
        'scheduledJobRun' => ['admin.jobs.runs', PermissionKey::SystemJobView, 'The failed runs'],
        'providerFault' => ['admin.providers', PermissionKey::SystemProviderView, 'The providers and their faults'],
        'providerFaultAt' => ['admin.providers.show', PermissionKey::SystemProviderView, 'The provider and its faults'],
        'securityEvent' => ['admin.queues.securityEvent', PermissionKey::SystemRateLimitView, 'The security event'],
    ];

    /**
     * @param  UrlGenerator  $urls  The screens' addresses.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * Where an item about anything but a person leads.
     *
     * @param  QueueItem  $item  The item.
     * @return ?array{label: string, address: string} Null where the person may not open that screen, or
     *                                                the kind is one this frontend does not know.
     */
    public function for(QueueItem $item): ?array
    {
        $kind = $item->record->kind instanceof QueueRecordKind ? $item->record->kind->value : $item->record->kind;
        $screen = match (true) {
            $kind === 'logEntry' && $item->staleBackup === true => 'staleBackup',
            $kind === 'providerFault' && $item->providerId !== null => 'providerFaultAt',
            default => $kind,
        };
        $to = self::SCREENS[$screen] ?? null;
        if ($to === null || ! $this->access->holds($to[1])) {
            return null;
        }
        $id = $item->record->id;
        $parameters = match ($screen) {
            'integrationKey' => ['integrationKeyId' => $id],
            'webhookDelivery' => ['webhookDeliveryId' => $id],
            'logEntry' => ['id' => $id],
            'scheduledJobRun' => ['status' => 'failed'],
            'providerFaultAt' => ['providerId' => (string) $item->providerId],
            'securityEvent' => ['securityEventId' => $id],
            default => [],
        };

        return ['label' => $to[2], 'address' => $this->urls->route($to[0], $parameters)];
    }
}
