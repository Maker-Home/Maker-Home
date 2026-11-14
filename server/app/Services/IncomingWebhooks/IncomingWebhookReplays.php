<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\RefusalCode;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\ProviderRecords;
use App\Services\Integrations\ProviderRegistry;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * Replaying a stored call, and giving up a failed one (docs/design.md OPS-13, INT-9, R213). A replayed
 * call waits again, and the same job as at its arrival is pushed for its record, so a failed call that
 * now succeeds lets the calls it held go on. Processing a call twice has no further effect, so a
 * processed call may be replayed too. A call that was refused is proven again first, by asking its
 * sender back where its provider can, and is refused again where it cannot.
 *
 * A failed call that will never succeed is given up: it is marked refused, so it holds nothing, the
 * count of a provider's unfinished calls can reach zero and the provider can be switched off, and the
 * job for its record is pushed so the calls it held go on. So is a waiting call whose provider has no
 * address now, off or not fitting, which nothing would ever work, and which would otherwise keep its
 * body for good. It keeps its body, and names who gave it up, so a proven call given up can still be
 * replayed.
 */
final readonly class IncomingWebhookReplays
{
    /**
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  ProviderRecords  $records  Names the call's provider.
     * @param  Dispatcher  $jobs  Pushes the record's job.
     * @param  LoggerInterface  $log  The log.
     * @param  ProviderRegistry  $registry  Whether the call's provider has an address now.
     * @param  ActorContext  $actors  Who gives a call up.
     */
    public function __construct(
        private IncomingWebhookRows $rows,
        private ProviderRecords $records,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private ProviderRegistry $registry,
        private ActorContext $actors,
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

    /**
     * Give up a failed call, or a waiting one whose provider has no address now. The caller is inside the
     * operation's transaction, with its actor set.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @return IncomingWebhookRow|Refusal The call as it now is: refused; a refusal with code `notFailed`
     *                                    for a call that has not failed, which is still to be worked or is
     *                                    done with.
     *
     * @throws \LogicException When the call is gone once given up, which inside one transaction it never is.
     */
    public function giveUp(IncomingWebhookRow $row): IncomingWebhookRow|Refusal
    {
        if (! $this->rows->giveUp($row, $this->byWhom(), ! $this->hasAddress($row->providerRecordId))) {
            return new Refusal(
                RefusalCode::NotFailed,
                'Only a call that failed, or one waiting for a provider that is off or does not fit, can be given up.',
                'The call is waiting for a provider that works it, processed or refused already.',
            );
        }
        $providerId = $this->records->publicIds()[$row->providerRecordId] ?? null;
        if ($providerId !== null && $row->recordKey !== null) {
            $this->jobs->dispatch(new WorkIncomingWebhooks($providerId->value, $row->recordKey));
        }
        $this->log->info('Incoming call given up', ['incomingWebhookId' => $row->publicId->value, 'was' => $row->state->value]);
        $given = $this->rows->find($row->publicId->value);
        if ($given === null) {
            throw new \LogicException('A call given up inside the transaction is still stored.');
        }

        return $given;
    }

    /**
     * Whether the provider of a call has an address now, and so works its waiting calls: it is installed,
     * receives calls, fits and is not off.
     *
     * @param  int  $providerRecordId  The provider's record.
     */
    private function hasAddress(int $providerRecordId): bool
    {
        foreach ($this->registry->installed() as $provider) {
            if ($provider->recordId === $providerRecordId) {
                return $provider->hasAddress();
            }
        }

        return false;
    }

    /**
     * Who gives a call up, in words that follow "Given up by".
     */
    private function byWhom(): string
    {
        $actor = $this->actors->current();

        return match (true) {
            $actor?->personId !== null => "the admin {$actor->personId}",
            $actor?->integrationKeyId !== null => "the integration key {$actor->integrationKeyId}",
            default => 'an admin',
        };
    }
}
