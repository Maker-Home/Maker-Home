<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\NamedLock;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Services\Integrations\ProviderRegistry;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Works the calls about one record of one provider (docs/design.md OPS-13, INT-9, PAY-54, D164): the
 * work of the queued job.
 *
 * It takes the record's work lock, so one worker at a time works a record, and calls about other records
 * do not wait for it. It then takes the record's calls in the order they arrived, one at a time, until
 * none waits: a call that is not yet proven is first proven by asking its sender back, and one that is
 * not genuine is refused and holds nothing; each proven call is processed in a transaction of its own,
 * with its row marked processed in the same transaction, so a call is processed whole or not at all. A
 * call that fails is marked failed and stops the walk, and it holds every later call about its record
 * until it is replayed. While the provider is off, its calls wait.
 */
final readonly class IncomingWebhookWorker
{
    /**
     * @param  ProviderRegistry  $registry  Finds the provider and hands over its receiver.
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  NamedLock  $locks  The work lock.
     * @param  ConnectionInterface  $database  The transaction each call is processed in.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private ConnectionInterface $database,
        private LoggerInterface $log,
    ) {}

    /**
     * Work a record's calls.
     *
     * @param  string  $providerId  The provider's public id.
     * @param  string  $recordKey  The record.
     * @param  float  $waitSeconds  How long to wait for another worker that is working the record now.
     * @return bool False when another worker held the record past the wait, so the job is tried again.
     *
     * @throws \Throwable What the database threw while a call was processed.
     */
    public function work(string $providerId, string $recordKey, float $waitSeconds): bool
    {
        $provider = $this->registry->find($providerId);
        if ($provider === null || $provider->recordId === null || ! $provider->receivesCalls()) {
            $this->log->warning('Incoming calls of a provider that is gone are left waiting', ['providerId' => $providerId]);

            return true;
        }
        $lock = IncomingWebhookLocks::work($provider->recordId, $recordKey);
        if (! $this->locks->takeForSession($lock, $waitSeconds)) {
            return false;
        }
        try {
            while (($row = $this->rows->next($provider->recordId, $recordKey)) !== null && $row->state === IncomingWebhookState::Waiting) {
                if (! $provider->state->isHanded()) {
                    break;
                }
                $receiver = $this->registry->webhookReceiver($provider);
                if ($receiver instanceof Refusal) {
                    $this->rows->markFailed($row, $receiver->message);

                    break;
                }
                if (! $row->proven) {
                    $proven = $this->prove($receiver, $row, $provider->can(WebhookReceiverAbility::AsksBack));
                    if ($proven === IncomingWebhookState::Failed) {
                        break;
                    }
                    if ($proven === IncomingWebhookState::Refused) {
                        continue;
                    }
                }
                $outcome = $this->process($receiver, $row);
                if ($outcome instanceof Refusal) {
                    $this->rows->markFailed($row, $outcome->message);
                    $this->log->warning('Incoming call failed and holds its record', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value]);

                    break;
                }
                $this->log->info('Incoming call processed', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value, 'summary' => $outcome->summary]);
            }
        } finally {
            $this->locks->releaseSession($lock);
        }

        return true;
    }

    /**
     * Prove a stored call by asking its sender back, as the job's first step (PAY-54).
     *
     * @param  WebhookReceiver  $receiver  The provider's receiver.
     * @param  IncomingWebhookRow  $row  The call.
     * @param  bool  $asksBack  Whether the provider declares it asks back.
     * @return IncomingWebhookState Waiting when it is now proven and is to be processed; refused when it is
     *                              not genuine; failed when the sender could not be asked, so it holds its record.
     */
    private function prove(WebhookReceiver $receiver, IncomingWebhookRow $row, bool $asksBack): IncomingWebhookState
    {
        if (! $asksBack) {
            $this->rows->markRefused($row, 'it carries no proof, and its provider cannot ask its sender back.');

            return IncomingWebhookState::Refused;
        }
        $proof = $receiver->askBack($row->call());
        if ($proof instanceof Refusal) {
            $this->rows->markFailed($row, $proof->message);

            return IncomingWebhookState::Failed;
        }
        if ($proof->verdict !== CallProofVerdict::Proven) {
            $this->rows->markRefused($row, (string) $proof->reason);
            $this->log->warning('Incoming call refused when its sender was asked back', ['incomingWebhookId' => $row->publicId->value]);

            return IncomingWebhookState::Refused;
        }
        $this->rows->markProven($row);

        return IncomingWebhookState::Waiting;
    }

    /**
     * Process a proven call in a transaction of its own, its row marked processed in the same one.
     *
     * @param  WebhookReceiver  $receiver  The provider's receiver.
     * @param  IncomingWebhookRow  $row  The call.
     * @return ProcessedCall|Refusal The refusal it failed with; nothing it did is kept then.
     *
     * @throws \Throwable What the database threw.
     */
    private function process(WebhookReceiver $receiver, IncomingWebhookRow $row): ProcessedCall|Refusal
    {
        $this->database->beginTransaction();
        try {
            $outcome = $receiver->process($row->call());
            if ($outcome instanceof Refusal) {
                $this->database->rollBack();

                return $outcome;
            }
            $this->rows->markProcessed($row);
            $this->database->commit();
        } catch (\Throwable $thrown) {
            $this->database->rollBack();

            throw $thrown;
        }

        return $outcome;
    }
}
