<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\ProviderRecords;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * Replaying a stored call (docs/design.md OPS-13, INT-9): it waits again, and the same job as at its
 * arrival is pushed for its record, so a failed call that now succeeds lets the calls it held go on.
 * Processing a call twice has no further effect, so a processed call may be replayed too. A call that
 * was refused is proven again first, by asking its sender back where its provider can, and is refused
 * again where it cannot.
 */
final readonly class IncomingWebhookReplays
{
    /**
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  ProviderRecords  $records  Names the call's provider.
     * @param  Dispatcher  $jobs  Pushes the record's job.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private IncomingWebhookRows $rows,
        private ProviderRecords $records,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Replay a call. The caller is inside the operation's transaction.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @return IncomingWebhookRow The call as it now is: waiting.
     */
    public function replay(IncomingWebhookRow $row): IncomingWebhookRow
    {
        $waiting = $this->rows->requeue($row);
        $providerId = $this->records->publicIds()[$row->providerRecordId] ?? null;
        if ($providerId !== null) {
            $this->jobs->dispatch(new WorkIncomingWebhooks($providerId->value, (string) $waiting->recordKey));
        }
        $this->log->info('Incoming call replayed', ['incomingWebhookId' => $row->publicId->value, 'was' => $row->state->value]);

        return $waiting;
    }
}
