<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueRecordType;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * Where a queue item leads (docs/design.md QUE-2, W-62 step 2): the screen on which the record its fact
 * is about is seen and fixed, offered only to a person who holds the permission that screen's operation
 * asks for. A person leads to their page; a key to the key's page; a webhook delivery to its page; a
 * line of the stored log to that line by its own id (R107), or to Backups where the item says it is the
 * backup watch's report of a stale backup; an item of the job queue to the job queue, since it is a job
 * that failed or one a worker holds too long; a failed run of a scheduled job to the failed runs; a
 * plugin's fault to that plugin's page, where the item names it, and otherwise to the plugins;
 * an item of the security events to its own page, which reads it by its id; a payment waiting for a
 * decision and a dispute each to its own page, even where the item is about a person ({@see OWN_PAGE}).
 * The one map from a type of record to its screen is here.
 */
final readonly class RecordLinks
{
    /** What each type of record leads to: the route, the permission it is offered for, and what the link says. */
    private const array SCREENS = [
        'integrationKey' => ['admin.keys.show', PermissionKey::SystemIntegrationKeyView, 'The key'],
        'webhookDelivery' => ['admin.webhookDeliveries.show', PermissionKey::SystemWebhookDeliveryView, 'The delivery'],
        'logEntry' => ['admin.log', PermissionKey::SystemLogView, 'The system log line'],
        'staleBackup' => ['admin.backups', PermissionKey::SystemBackupView, 'The backups'],
        'jobQueueItem' => ['admin.jobs.queue', PermissionKey::SystemJobView, 'Background tasks'],
        'scheduledJobRun' => ['admin.jobs.runs', PermissionKey::SystemJobView, 'The failed runs'],
        'pluginFault' => ['admin.plugins', PermissionKey::SystemPluginView, 'The plugins and their problems'],
        'pluginFaultAt' => ['admin.plugins.show', PermissionKey::SystemPluginView, 'The plugin and its problems'],
        'securityEvent' => ['admin.queues.securityEvent', PermissionKey::SystemRateLimitView, 'The security event'],
        'payment' => ['admin.payments.show', PermissionKey::MoneyPaymentView, 'The payment'],
        'dispute' => ['admin.disputes.show', PermissionKey::MoneyDisputeView, 'The dispute'],
        'recoveryCase' => ['admin.recoveryCases.show', PermissionKey::MoneyRecoveryView, 'The recovery case'],
        'methodRequest' => ['admin.methodRequests.index', PermissionKey::MoneyRecoveryList, 'The payment method requests'],
    ];

    /**
     * The types of record that lead to their own page even where the item is about a person: a payment
     * waiting for the treasurer's decision, a dispute and a case of a failed payment are worked on their
     * own pages, and a request to save a payment method on the list of them (W-16, W-123, PAY-26, PAY-49).
     */
    public const array OWN_PAGE = ['payment', 'dispute', 'recoveryCase', 'methodRequest'];

    /**
     * @param  UrlGenerator  $urls  The screens' addresses.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * Where an item about anything but a person, or about a record of {@see OWN_PAGE}, leads.
     *
     * @param  QueueItem  $item  The item.
     * @return ?array{label: string, address: string} Null where the person may not open that screen, or
     *                                                the type is one this frontend does not know.
     */
    public function for(QueueItem $item): ?array
    {
        $type = $item->record->type instanceof QueueRecordType ? $item->record->type->value : $item->record->type;
        $screen = match (true) {
            $type === 'logEntry' && $item->staleBackup === true => 'staleBackup',
            $type === 'pluginFault' && $item->pluginId !== null => 'pluginFaultAt',
            default => $type,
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
            'pluginFaultAt' => ['pluginId' => (string) $item->pluginId],
            'securityEvent' => ['securityEventId' => $id],
            'payment' => ['paymentId' => $id],
            'dispute' => ['disputeId' => $id],
            'recoveryCase' => ['recoveryCaseId' => $id],
            default => [],
        };

        return ['label' => $to[2], 'address' => $this->urls->route($to[0], $parameters)];
    }
}
