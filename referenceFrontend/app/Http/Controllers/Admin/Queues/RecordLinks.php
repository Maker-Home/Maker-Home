<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueItemRecordKind;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Where a queue item leads (docs/design.md QUE-2, W-62 step 2): the screen on which the record its fact
 * is about is seen and fixed, offered only to a person who holds the permission that screen's operation
 * asks for. A person leads to their page; a key to the key's page; a webhook delivery to its page; a
 * line of the stored log to that line by its own id (R107); a failed job and a failed run of a scheduled
 * job to the failed ones of the job queue and of the runs; a provider's fault to the providers, since an
 * item names the fault and not its provider; a security event to the rate limits. The one map from a kind
 * of record to its screen is here.
 */
final readonly class RecordLinks
{
    /** What each kind of record leads to: the route, the permission it is offered for, and what the link says. */
    private const array SCREENS = [
        'integrationKey' => ['admin.keys.show', PermissionKey::SystemIntegrationKeyView, 'The key'],
        'webhookDelivery' => ['admin.webhookDeliveries.show', PermissionKey::SystemWebhookDeliveryView, 'The delivery'],
        'logEntry' => ['admin.log', PermissionKey::SystemLogView, 'The log line'],
        'jobQueueItem' => ['admin.jobs.queue', PermissionKey::SystemJobView, 'The failed jobs'],
        'scheduledJobRun' => ['admin.jobs.runs', PermissionKey::SystemJobView, 'The failed runs'],
        'providerFault' => ['admin.providers', PermissionKey::SystemProviderView, 'The providers and their faults'],
        'securityEvent' => ['admin.limits.index', PermissionKey::SystemRateLimitView, 'The rate limits'],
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
        $kind = $item->record->kind instanceof QueueItemRecordKind ? $item->record->kind->value : $item->record->kind;
        $screen = self::SCREENS[$kind] ?? null;
        if ($screen === null || ! $this->access->holds($screen[1])) {
            return null;
        }
        $id = $item->record->id;
        $parameters = match ($kind) {
            'integrationKey' => ['integrationKeyId' => $id],
            'webhookDelivery' => ['webhookDeliveryId' => $id],
            'logEntry' => ['id' => $id],
            'jobQueueItem' => ['state' => 'failed'],
            'scheduledJobRun' => ['status' => 'failed'],
            default => [],
        };

        return ['label' => $screen[2], 'address' => $this->urls->route($screen[0], $parameters)];
    }
}
