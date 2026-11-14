<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\ProcessedCall;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\NamedLock;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\Integrations\CallProofVerdict;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\PaymentReportHandOver;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\UnfitProviderReports;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Works the calls about one record of one provider (docs/design.md OPS-13, INT-9, PAY-54, SEC-26, D164):
 * the work of the queued job.
 *
 * It takes the record's work lock, so one worker at a time works a record, and calls about other records
 * do not wait for it. It then takes the record's calls in the order they arrived, one at a time, until
 * none waits: a call that is not yet proven is first proven by asking its sender back, and one that is
 * not genuine is refused and holds nothing, and is counted as a refused credential against the address it
 * came from, as a call refused at the door is (SEC-28), and so is one whose provider cannot ask back;
 * one proven by asking back is named by the sender's id the answer gives, as the door names a call it
 * proves, so a second arrival of the same call is taken as done and not worked again (R205);
 * each proven call is processed in a transaction of its own,
 * with its row marked processed in the same transaction, so a call is processed whole or not at all. A
 * proven call that fails is marked failed and stops the walk, and it holds every later call about its
 * record until it is replayed.
 *
 * A call nobody has proven never holds its record for long. When its sender cannot be asked now, it goes
 * on waiting and a job is pushed to ask again later, with growing delays; after {@see ASK_BACK_TRIES}
 * tries it is refused. One job works at most {@see MAX_CALLS_PER_JOB} calls, and starts none after
 * {@see WALK_SECONDS}, then hands the rest of its record to a fresh job, so a backlog never outlasts the
 * job's time limit. While the provider cannot be handed out (its folder changed, or it does not fit) its
 * calls wait, and an admin giving it its state again pushes their jobs; while this worker cannot find the
 * provider at all, the job is tried again later.
 */
final readonly class IncomingWebhookWorker
{
    /** The most calls one job works before it hands the rest of its record to a fresh job. */
    public const int MAX_CALLS_PER_JOB = 20;

    /** How long one job goes on starting calls, in seconds, before it hands the rest to a fresh job. */
    public const int WALK_SECONDS = 10;

    /** How many tries asking the sender of an unproven call back has before the call is refused. */
    public const int ASK_BACK_TRIES = 5;

    /** The seconds before each later try at asking back, growing; the last repeats. */
    public const array ASK_BACK_DELAYS_SECONDS = [60, 300, 1800, 3600];

    /** The seconds before a job is tried again when another worker held the record past the wait. */
    public const int BUSY_RETRY_SECONDS = 5;

    /** The seconds before a job is tried again when this worker cannot find the provider. */
    public const int MISSING_RETRY_SECONDS = 60;

    /**
     * @param  ProviderRegistry  $registry  Finds the provider and hands over its receiver.
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  NamedLock  $locks  The work lock.
     * @param  ConnectionInterface  $database  The transaction each call is processed in.
     * @param  Dispatcher  $jobs  Pushes the record's next job.
     * @param  ClockInterface  $clock  Times the walk.
     * @param  LoggerInterface  $log  The log.
     * @param  RefusedCredentialLimit  $refusedCredentials  Counts a call refused unproven against its address.
     * @param  PaymentReportHandOver  $reports  Gives the core what a payment provider's processed call reports.
     * @param  UnfitProviderReports  $unfit  Reports a provider in a state it is handed in that does not fit.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private ConnectionInterface $database,
        private Dispatcher $jobs,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private RefusedCredentialLimit $refusedCredentials,
        private PaymentReportHandOver $reports,
        private UnfitProviderReports $unfit,
    ) {}

    /**
     * Work a record's calls.
     *
     * @param  string  $providerId  The provider's public id.
     * @param  string  $recordKey  The record.
     * @param  float  $waitSeconds  How long to wait for another worker that is working the record now.
     * @return ?int Null when the job is done; otherwise the seconds after which the job is to be tried
     *              again: another worker held the record past the wait, or the provider cannot be found.
     *
     * @throws \Throwable What the database threw while a call was processed.
     */
    public function work(string $providerId, string $recordKey, float $waitSeconds): ?int
    {
        $provider = $this->registry->find($providerId);
        if ($provider === null || $provider->recordId === null || ! $provider->receivesCalls()) {
            $this->log->warning('Incoming calls wait for a provider this worker cannot find', ['providerId' => $providerId]);

            return self::MISSING_RETRY_SECONDS;
        }
        if (! $provider->hasAddress()) {
            $this->log->info('Incoming calls wait until their provider is handed out again', ['provider' => $provider->name()]);
            if ($provider->unfit !== null && $provider->state->isHanded()) {
                $this->unfit->report($provider);
            }

            return null;
        }
        $lock = IncomingWebhookLocks::work($provider->recordId, $recordKey);
        if (! $this->locks->takeForSession($lock, $waitSeconds)) {
            return self::BUSY_RETRY_SECONDS;
        }
        try {
            $this->walk($provider, $recordKey);
        } finally {
            $this->locks->releaseSession($lock);
        }

        return null;
    }

    /**
     * Settle the call a job left undone when it failed for good (it was killed past its time limit, or
     * ran out of tries), so the call shows where it stands and can be replayed: a proven call is failed,
     * and holds its record as one that failed does; an unproven one is refused. Nothing is settled while
     * another worker is working the record.
     *
     * @param  string  $providerId  The provider's public id.
     * @param  string  $recordKey  The record.
     * @param  string  $why  What the job failed with, in words that carry nothing of a call.
     */
    public function giveUp(string $providerId, string $recordKey, string $why): void
    {
        $provider = $this->registry->find($providerId);
        if ($provider === null || $provider->recordId === null) {
            return;
        }
        $lock = IncomingWebhookLocks::work($provider->recordId, $recordKey);
        if (! $this->locks->takeForSession($lock, 0.0)) {
            return;
        }
        try {
            $row = $this->rows->next($provider->recordId, $recordKey);
            if ($row !== null && $row->state === IncomingWebhookState::Waiting) {
                if ($row->proven) {
                    $this->rows->markFailed($row, 'Its job ended before it was done: '.$why);
                } else {
                    $this->rows->markRefused($row, 'its job ended before it could be proven: '.$why);
                }
                $this->log->warning('Incoming call settled after its job failed', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value]);
            }
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Walk a record's waiting calls, under its work lock.
     *
     * @param  InstalledProvider  $provider  The provider, which has an address.
     * @param  string  $recordKey  The record.
     *
     * @throws \Throwable What the database threw while a call was processed.
     */
    private function walk(InstalledProvider $provider, string $recordKey): void
    {
        $recordId = (int) $provider->recordId;
        $started = (float) $this->clock->now()->format('U.u');
        $worked = 0;
        while (($row = $this->rows->next($recordId, $recordKey)) !== null && $row->state === IncomingWebhookState::Waiting) {
            if ($worked >= self::MAX_CALLS_PER_JOB || (float) $this->clock->now()->format('U.u') - $started >= self::WALK_SECONDS) {
                $this->jobs->dispatch(new WorkIncomingWebhooks($provider->id->value, $recordKey));

                return;
            }
            $worked++;
            $receiver = $this->registry->webhookReceiver($provider);
            if (! $row->proven) {
                $proven = $this->prove($receiver, $row, $provider->can(WebhookReceiverAbility::AsksBack));
                if (is_int($proven)) {
                    $this->jobs->dispatch((new WorkIncomingWebhooks($provider->id->value, $recordKey))->delay($proven));

                    return;
                }
                if ($proven === IncomingWebhookState::Refused || $proven === IncomingWebhookState::Processed) {
                    continue;
                }
            }
            $outcome = $receiver instanceof Refusal ? $receiver : $this->process($provider, $receiver, $row);
            if ($outcome instanceof Refusal) {
                $this->rows->markFailed($row, $outcome->message);
                $this->log->warning('Incoming call failed and holds its record', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value]);

                return;
            }
            $this->log->info('Incoming call processed', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value, 'summary' => $outcome->summary]);
        }
    }

    /**
     * Prove a stored call by asking its sender back, as the job's first step (PAY-54).
     *
     * @param  WebhookReceiver|Refusal  $receiver  The provider's receiver, or why it could not be made.
     * @param  IncomingWebhookRow  $row  The call.
     * @param  bool  $asksBack  Whether the provider declares it asks back.
     * @return IncomingWebhookState|int Waiting when it is now proven and is to be processed; processed when
     *                                  it is proven and its sender's id names a call that arrived before,
     *                                  which is taken as done and not worked again, as the door takes it
     *                                  (R205); refused when it is not genuine, cannot be proven, or its
     *                                  sender could not be asked in its tries; otherwise the seconds after
     *                                  which to ask again.
     */
    private function prove(WebhookReceiver|Refusal $receiver, IncomingWebhookRow $row, bool $asksBack): IncomingWebhookState|int
    {
        if (! $asksBack) {
            $this->rows->markRefused($row, 'it carries no proof, and its provider cannot ask its sender back.');
            $this->countRefused($row);

            return IncomingWebhookState::Refused;
        }
        if ($row->body === null) {
            $this->rows->markRefused($row, 'its body was not kept, so its sender cannot be asked about it.');

            return IncomingWebhookState::Refused;
        }
        $proof = $receiver instanceof Refusal ? $receiver : $receiver->askBack($row->call());
        if ($proof instanceof Refusal) {
            $tries = $this->rows->markUnreached($row, $proof->message);
            if ($tries >= self::ASK_BACK_TRIES) {
                $this->rows->markRefused($row, "its sender could not be asked in {$tries} tries.");
                $this->log->warning('Incoming call refused when its sender could not be asked back', ['incomingWebhookId' => $row->publicId->value]);

                return IncomingWebhookState::Refused;
            }

            return self::ASK_BACK_DELAYS_SECONDS[min($tries, count(self::ASK_BACK_DELAYS_SECONDS)) - 1];
        }
        if ($proof->verdict !== CallProofVerdict::Proven) {
            $this->rows->markRefused($row, (string) $proof->reason);
            $this->countRefused($row);
            $this->log->warning('Incoming call refused when its sender was asked back', ['incomingWebhookId' => $row->publicId->value]);

            return IncomingWebhookState::Refused;
        }
        if ($proof->senderCallId !== null && $this->rows->arrivedBefore($row->providerRecordId, $proof->senderCallId)) {
            $this->rows->markProven($row);
            $this->rows->markProcessed($row);
            $this->log->info('Incoming call taken before: proven by asking back and taken as done, not worked again', ['incomingWebhookId' => $row->publicId->value]);

            return IncomingWebhookState::Processed;
        }
        $this->rows->markProven($row, $proof->senderCallId);

        return IncomingWebhookState::Waiting;
    }

    /**
     * Count a call refused unproven against the address it came from; one stored before the address was
     * kept is counted against nothing.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    private function countRefused(IncomingWebhookRow $row): void
    {
        $address = $this->rows->callerAddressOf($row);
        if ($address !== null) {
            $this->refusedCredentials->refusedCredential($address);
        }
    }

    /**
     * Process a proven call in a transaction of its own, its row marked processed in the same one, after
     * what the call reports is given to the core with the provider's name, outside the provider's guarded
     * call.
     *
     * @param  InstalledProvider  $provider  The provider whose call it is.
     * @param  WebhookReceiver  $receiver  The provider's receiver.
     * @param  IncomingWebhookRow  $row  The call.
     * @return ProcessedCall|Refusal The refusal it failed with; nothing it did is kept then.
     *
     * @throws \Throwable What the database threw.
     */
    private function process(InstalledProvider $provider, WebhookReceiver $receiver, IncomingWebhookRow $row): ProcessedCall|Refusal
    {
        if ($row->body === null) {
            return new Refusal(RefusalCode::Unexpected, 'The call\'s body was not kept.', 'A proven call keeps its body.');
        }
        $this->database->beginTransaction();
        try {
            $outcome = $receiver->process($row->call());
            $handed = $outcome instanceof Refusal ? $outcome : $this->reports->hand($provider, $outcome);
            if ($handed instanceof Refusal) {
                $this->database->rollBack();

                return $handed;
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
