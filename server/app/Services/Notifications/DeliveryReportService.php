<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\Notifications\MessageState;
use App\Enums\People\SuppressionReason;
use App\Models\People\Person;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * What a bounce or a complaint means (MSG-6, NTF-6): the core's taker of the delivery
 * reports a transport hears of, in one transaction.
 *
 * The message the report names is marked bounced or complained, and `message.bounced` or
 * `message.complained` is announced about it. A complaint, and a bounce the transport says is for good,
 * put the address on the do-not-send list, which every later send obeys, so the next channel is tried;
 * a passing bounce marks the message and lists nothing. The address listed is the one on the message's
 * record, which it was sent to and the person has on file, whatever address the report names; a
 * report of a message unknown here lists the address the report names. Taking the same report again
 * changes nothing and announces nothing.
 */
final readonly class DeliveryReportService implements DeliveryReports
{
    /**
     * @param  ConnectionResolverInterface  $connections  The report's transaction. Its default connection is
     *                                                    asked at each call.
     * @param  MessageRecords  $records  The messages.
     * @param  SuppressionListService  $doNotSend  The do-not-send list.
     * @param  HookAnnouncer  $hooks  Announces what happened to the message.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private MessageRecords $records,
        private SuppressionListService $doNotSend,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
    ) {}

    /**
     * Take one report.
     *
     * @param  DeliveryReport  $report  The report.
     */
    #[\Override]
    public function record(DeliveryReport $report): true
    {
        return $this->connections->connection()->transaction(function () use ($report): true {
            $complained = $report->type === DeliveryReportType::Complained;
            $state = $complained ? MessageState::Complained : MessageState::Bounced;
            $message = $this->records->lockByExternalId($report->externalMessageId);
            if ($message !== null && ! in_array($message->state, [MessageState::Bounced, MessageState::Complained], true)) {
                $this->records->markReported($message, $state);
                $personId = $message->person_id === null ? null : Person::query()->whereKey($message->person_id)->value('public_id');
                $this->hooks->announce($complained ? HookName::MessageComplained : HookName::MessageBounced, [
                    'messageId' => $message->public_id,
                    'personId' => is_string($personId) ? $personId : null,
                    'notificationKey' => $message->notification_key,
                    'channel' => $message->channel->value,
                    'permanent' => $complained || $report->permanent,
                ]);
            }
            if ($complained || $report->permanent) {
                $listed = $this->doNotSend->add($message->address ?? $report->address, $complained ? SuppressionReason::Complained : SuppressionReason::Bounced, $message);
                if ($listed) {
                    $this->log->info('Address put on the do-not-send list', ['messageId' => $message?->public_id, 'type' => $report->type->value]);
                }
            }

            return true;
        });
    }
}
