<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResult;
use App\Contracts\NamedLock;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\WebhookReceiverAbility;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\PaymentReportHandOver;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\UnfitPluginReports;
use App\Services\RateLimits\SourceLimiter;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\System\AlertHandler;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Works the calls about one record of one plugin (docs/design.md OPS-13, INT-9, PAY-54, SEC-26, D164):
 * the work of the queued job.
 *
 * It takes the record's work lock, so one worker at a time works a record, and calls about other records
 * do not wait for it. It then takes the record's calls in the order they arrived, one at a time, until
 * none waits: a call that is not yet proven is first proven by asking its sender back, and one that is
 * not genuine is refused and holds nothing, and is counted as a refused credential against the address it
 * came from, a failure of the incoming notification class, as a call refused at the door is (SEC-28); one proven by asking back is named by the sender's id the answer gives, as the door names a call it
 * proves, so a second arrival of the same call is taken as done and not worked again (R205);
 * each proven call is processed in a transaction of its own,
 * with its row marked processed in the same transaction, so a call is processed whole or not at all. A
 * proven call that fails is marked failed and stops the walk, and it holds every later call about its
 * record until it is replayed. A call whose kept body no key this process holds reads is failed so, and
 * the job ends well, so an admin can put back the key and replay it, or give it up (SEC-64, INT-15).
 *
 * A call is refused only when its sender answered that it is not genuine, or when an admin gives it up
 * (PAY-55). When its sender cannot be asked now (an outage, a setting that is missing, a fault of the
 * plugin's, or a plugin whose manifest no longer says that it asks back), the call goes on waiting with what is kept of it, keeps its place in its record's order,
 * and a job is pushed to ask again once a delay has passed, the delays growing to the longest, which then
 * repeats for as long as it takes; the calls behind it wait, as they do behind any call not yet worked. A
 * try is spent only when its delay has passed: a job that finds the record's first call not yet due ends
 * without asking, and the delayed job comes back for it. When a call of a plugin first passes
 * {@see ASK_BACK_TRIES} tries, one error is logged, which alerts and reaches the system faults list, and
 * no second one while any call of that plugin still waits so. A call proven by asking back takes back
 * the failure the door counted of it against its address, within the minute it was counted in (SEC-20).
 *
 * One job works at most {@see MAX_CALLS_PER_JOB} calls, and starts none after {@see WALK_SECONDS}, then
 * hands the rest of its record to a fresh job, so a backlog never outlasts the job's time limit. Each call
 * a job begins is marked with the job's run, under the work lock, so a job that fails for good settles
 * only a call it began ({@see giveUp()}). A record another worker holds past the wait costs the job no
 * try: a fresh job is pushed for a little later. While the plugin cannot be handed out (its folder
 * changed, or it does not fit) its calls wait, and an admin giving it its state again pushes their jobs;
 * while this worker cannot find the plugin at all, the job is tried again later.
 */
final readonly class IncomingWebhookWorker
{
    /** The most calls one job works before it hands the rest of its record to a fresh job. */
    public const int MAX_CALLS_PER_JOB = 20;

    /** How long one job goes on starting calls, in seconds, before it hands the rest to a fresh job. */
    public const int WALK_SECONDS = 10;

    /** How many tries at asking the sender of an unproven call back fail before an error is logged. */
    public const int ASK_BACK_TRIES = 5;

    /** The seconds before each later try at asking back, growing; the last repeats for as long as it takes. */
    public const array ASK_BACK_DELAYS_SECONDS = [60, 300, 1800, 3600];

    /** The seconds before a fresh job is pushed when another worker held the record past the wait. */
    public const int BUSY_RETRY_SECONDS = 5;

    /** How long counting a plugin's calls that wait for their sender waits for another worker, in seconds. */
    private const float OUTAGE_WAIT_SECONDS = 5.0;

    /** The seconds before a job is tried again when this worker cannot find the plugin. */
    public const int MISSING_RETRY_SECONDS = 60;

    /**
     * @param  PluginRegistry  $registry  Finds the plugin and hands over its receiver.
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  NamedLock  $locks  The work lock.
     * @param  ConnectionResolverInterface  $connections  The transaction each call is processed in. Its default connection is asked at each call.
     * @param  Dispatcher  $jobs  Pushes the record's next job.
     * @param  ClockInterface  $clock  Times the walk.
     * @param  LoggerInterface  $log  The log.
     * @param  FailureLimit  $failures  Counts a call refused unproven against its address, and takes back a count made of one proven since.
     * @param  PaymentReportHandOver  $reports  Gives the core what a payment plugin's processed call reports.
     * @param  UnfitPluginReports  $unfit  Reports a plugin in a state it is handed in that does not fit.
     */
    public function __construct(
        private PluginRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private ConnectionResolverInterface $connections,
        private Dispatcher $jobs,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private FailureLimit $failures,
        private PaymentReportHandOver $reports,
        private UnfitPluginReports $unfit,
    ) {}

    /**
     * Work a record's calls. When another worker holds the record past the wait, a fresh job is pushed for
     * {@see BUSY_RETRY_SECONDS} later, so the job spends none of its own tries on a busy record.
     *
     * @param  string  $pluginId  The plugin's public id.
     * @param  string  $recordKey  The record.
     * @param  float  $waitSeconds  How long to wait for another worker that is working the record now.
     * @param  string  $run  The job's run, which marks each call it begins.
     * @return ?int Null when the job is done; otherwise the seconds after which the job is to be tried
     *              again, when the plugin cannot be found.
     *
     * @throws \Throwable What the database threw while a call was processed.
     */
    public function work(string $pluginId, string $recordKey, float $waitSeconds, string $run): ?int
    {
        $plugin = $this->registry->find($pluginId);
        if ($plugin === null || $plugin->recordId === null || ! $plugin->receivesCalls()) {
            $this->log->warning('Incoming calls wait for a plugin this worker cannot find', ['pluginId' => $pluginId]);

            return self::MISSING_RETRY_SECONDS;
        }
        if (! $plugin->hasAddress()) {
            $this->log->info('Incoming calls wait until their plugin is handed out again', ['plugin' => $plugin->name()]);
            if ($plugin->unfit !== null && $plugin->state === PluginState::InUse) {
                $this->unfit->report($plugin);
            }

            return null;
        }
        $lock = IncomingWebhookLocks::work($plugin->recordId, $recordKey);
        if (! $this->locks->acquireForSession($lock, $waitSeconds)) {
            $this->jobs->dispatch((new WorkIncomingWebhooks($plugin->id->value, $recordKey))->delay(self::BUSY_RETRY_SECONDS));

            return null;
        }
        try {
            $this->walk($plugin, $recordKey, $run);
        } finally {
            $this->locks->releaseForSession($lock);
        }

        return null;
    }

    /**
     * Settle the call a job left undone when it failed for good (it was killed past its time limit, or
     * ran out of tries), so the call shows where it stands: only the record's first call, only while it
     * waits, and only when this run of the job began it. A proven call is failed, and holds its record as
     * one that failed does, to be replayed. An unproven one was being asked about, so the try is counted
     * as one that could not reach its sender, it goes on waiting, and the record's job is pushed for when
     * its delay has passed. Nothing is settled while another worker is working the record.
     *
     * @param  string  $pluginId  The plugin's public id.
     * @param  string  $recordKey  The record.
     * @param  string  $run  The failed job's run.
     * @param  string  $why  What the job failed with, in words that carry nothing of a call.
     */
    public function giveUp(string $pluginId, string $recordKey, string $run, string $why): void
    {
        $plugin = $this->registry->find($pluginId);
        if ($plugin === null || $plugin->recordId === null) {
            return;
        }
        $lock = IncomingWebhookLocks::work($plugin->recordId, $recordKey);
        if (! $this->locks->acquireForSession($lock, 0.0)) {
            return;
        }
        try {
            $row = $this->rows->next($plugin->recordId, $recordKey);
            if ($row !== null && $row->state === IncomingWebhookState::Waiting && $row->startedBy === $run) {
                if ($row->proven) {
                    $this->rows->markFailed($row, 'Its job ended before it was done: '.$why);
                } else {
                    $this->unreached($plugin, $row, 'its job ended before its sender answered: '.$why);
                }
                $this->log->warning('Incoming call settled after its job failed', ['plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value]);
            }
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Walk a record's waiting calls, under its work lock.
     *
     * @param  InstalledPlugin  $plugin  The plugin, which has an address.
     * @param  string  $recordKey  The record.
     * @param  string  $run  The job's run.
     *
     * @throws \Throwable What the database threw while a call was processed.
     */
    private function walk(InstalledPlugin $plugin, string $recordKey, string $run): void
    {
        $recordId = (int) $plugin->recordId;
        $started = (float) $this->clock->now()->format('U.u');
        $worked = 0;
        while (($row = $this->rows->next($recordId, $recordKey)) !== null && $row->state === IncomingWebhookState::Waiting) {
            if ($worked >= self::MAX_CALLS_PER_JOB || (float) $this->clock->now()->format('U.u') - $started >= self::WALK_SECONDS) {
                $this->jobs->dispatch(new WorkIncomingWebhooks($plugin->id->value, $recordKey));

                return;
            }
            if ($row->keptUnreadable) {
                $this->rows->markFailed($row, 'What was kept of it cannot be read with the keys the server holds now. Put back the key it was kept under, or give it up.');
                $this->log->error('Incoming call failed: what was kept of it cannot be read', [AlertHandler::ABOUT => 'plugin '.$plugin->name(), 'plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value]);

                return;
            }
            if (! $row->proven && ! $this->isDue($row)) {
                return;
            }
            $worked++;
            $row = $this->rows->markStarted($row, $run);
            $receiver = $this->registry->webhookReceiver($plugin);
            if (! $row->proven) {
                $proven = $this->prove($plugin, $receiver, $row);
                if ($proven === null) {
                    return;
                }
                if ($proven === IncomingWebhookState::Refused || $proven === IncomingWebhookState::Processed) {
                    continue;
                }
            }
            $outcome = $receiver instanceof Refusal ? $receiver : $this->process($plugin, $receiver, $row);
            if ($outcome instanceof Refusal) {
                $this->rows->markFailed($row, $outcome->message);
                $this->log->warning('Incoming call failed and holds its record', ['plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value]);

                return;
            }
            $this->log->info('Incoming call processed', ['plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value, 'summary' => $outcome->summary]);
        }
    }

    /**
     * Prove a stored call by asking its sender back, as the job's first step (PAY-54).
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call it is.
     * @param  WebhookReceiver|Refusal  $receiver  The plugin's receiver, or why it could not be made.
     * @param  IncomingWebhookRow  $row  The call, due to be asked about.
     * @return ?IncomingWebhookState Waiting when it is now proven and is to be processed; processed when it
     *                               is proven and its sender's id names a call that arrived before, which
     *                               is taken as done and not worked again, as the door takes it (R205);
     *                               refused when it is not genuine or cannot be proven; null when its
     *                               sender could not be asked now, and it waits to be asked again.
     */
    private function prove(InstalledPlugin $plugin, WebhookReceiver|Refusal $receiver, IncomingWebhookRow $row): ?IncomingWebhookState
    {
        if (! $plugin->can(WebhookReceiverAbility::VerifiesWithSender)) {
            $this->unreached($plugin, $row, 'its plugin no longer says that it asks its sender back.');

            return null;
        }
        if ($row->body === null) {
            $this->rows->markRefused($row, 'its body was not kept, so its sender cannot be asked about it.');

            return IncomingWebhookState::Refused;
        }
        $proof = $receiver instanceof Refusal ? $receiver : $receiver->verifyWithSender($row->call());
        if ($proof instanceof Refusal) {
            $this->unreached($plugin, $row, $proof->message);

            return null;
        }
        if ($proof->status !== WebhookVerificationStatus::Verified) {
            $this->rows->markRefused($row, (string) $proof->reason);
            $this->countRefused($row);
            $this->log->warning('Incoming call refused when its sender was asked back', ['incomingWebhookId' => $row->publicId->value]);

            return IncomingWebhookState::Refused;
        }
        $this->takeBackCount($row);
        if ($proof->eventId !== null && $this->rows->arrivedBefore($row->pluginRecordId, $proof->eventId)) {
            $this->rows->markProcessed($row);
            $this->log->info('Incoming call taken before: proven by asking back and taken as done, not worked again', ['incomingWebhookId' => $row->publicId->value]);

            return IncomingWebhookState::Processed;
        }
        $this->rows->markProven($row, $proof->eventId);

        return IncomingWebhookState::Waiting;
    }

    /**
     * Count a try that could not reach the sender of an unproven call, which goes on waiting, and push the
     * record's job for when its delay has passed, in one transaction: the job queue is a table of the
     * same database, so the try is never counted without the job that asks again, and a push that fails
     * leaves the call due as it was. The try that first takes a call of the plugin past
     * {@see ASK_BACK_TRIES} logs one error, unless another call of the plugin waits so already; the
     * count and the check are made under one lock for the plugin, so two workers log one error. What is
     * logged is logged once the transaction has committed.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call it is.
     * @param  IncomingWebhookRow  $row  The call.
     * @param  string  $why  What the try failed with, in words that carry nothing of it.
     *
     * @throws \Throwable What the database or the queue threw; nothing of the try is then written.
     */
    private function unreached(InstalledPlugin $plugin, IncomingWebhookRow $row, string $why): void
    {
        $lock = IncomingWebhookLocks::senderOutage($row->pluginRecordId);
        $locked = $this->locks->acquireForSession($lock, self::OUTAGE_WAIT_SECONDS);
        $first = false;
        try {
            $row = $this->connections->connection()->transaction(function () use ($plugin, $row, $why, $locked, &$first): IncomingWebhookRow {
                $tried = $this->rows->markUnreached($row, $why);
                $first = $tried->askTries === self::ASK_BACK_TRIES && (! $locked || ! $this->rows->othersWaitForTheirSender($tried->pluginRecordId, self::ASK_BACK_TRIES, $tried->id));
                $this->jobs->dispatch((new WorkIncomingWebhooks($plugin->id->value, (string) $tried->recordKey))->delay(self::dueAt($tried)));

                return $tried;
            });
        } finally {
            if ($locked) {
                $this->locks->releaseForSession($lock);
            }
        }
        if ($first) {
            $this->log->error('Incoming calls wait for a sender that could not be asked', [AlertHandler::ABOUT => 'plugin '.$plugin->name(), 'plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value, 'tries' => $row->askTries]);
        } else {
            $this->log->warning('Incoming call waits: its sender could not be asked now', ['plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value, 'tries' => $row->askTries]);
        }
    }

    /**
     * Whether an unproven call is due to be asked about: never asked, or its delay has passed.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    private function isDue(IncomingWebhookRow $row): bool
    {
        return $row->askedAt === null || $this->clock->now()->getTimestamp() >= self::dueAt($row)->getTimestamp();
    }

    /**
     * When an unproven call that was asked about is next to be asked: the whole second after it was last
     * asked, and the delay its tries give, the last delay repeating. A job pushed for that moment finds it due.
     *
     * @param  IncomingWebhookRow  $row  The call, asked at least once.
     */
    private static function dueAt(IncomingWebhookRow $row): \DateTimeImmutable
    {
        $asked = $row->askedAt ?? new \DateTimeImmutable('@0');
        $delays = self::ASK_BACK_DELAYS_SECONDS;
        $delay = $delays[min(max($row->askTries, 1), count($delays)) - 1];
        $second = $asked->getTimestamp() + ((int) $asked->format('u') > 0 ? 1 : 0);

        return new \DateTimeImmutable('@'.($second + $delay));
    }

    /**
     * Take back the failure the door counted of a call as it was stored, once: the row's mark is cleared
     * whenever, and the count itself is taken back only while it still stands, in the minute of the
     * failure window the call arrived in. Past it the count has ended with its minute, and taking one off
     * what the address counts now would take another call's (SEC-20).
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    private function takeBackCount(IncomingWebhookRow $row): void
    {
        $address = $this->rows->takeBackCount($row);
        if ($address !== null && intdiv($this->clock->now()->getTimestamp(), SourceLimiter::WINDOW_SECONDS) === intdiv($row->receivedAt->getTimestamp(), SourceLimiter::WINDOW_SECONDS)) {
            $this->failures->decrementUnproven(RateLimitClass::IncomingNotification, $address);
        }
    }

    /**
     * Count a call refused unproven against the address it came from, as a refused credential with its
     * security event, a failure of the incoming notification class; where the door counted it as it was stored, that count is taken back first, so the
     * call is counted once. One stored before the address was kept is counted against nothing.
     *
     * @param  IncomingWebhookRow  $row  The call.
     */
    private function countRefused(IncomingWebhookRow $row): void
    {
        $this->takeBackCount($row);
        $address = $this->rows->callerAddressOf($row);
        if ($address !== null) {
            $this->failures->countRefusedCredential(RateLimitClass::IncomingNotification, $address);
        }
    }

    /**
     * Process a proven call in a transaction of its own, its row marked processed in the same one, after
     * what the call reports is given to the core with the plugin's name, outside the plugin's guarded
     * call.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call it is.
     * @param  WebhookReceiver  $receiver  The plugin's receiver.
     * @param  IncomingWebhookRow  $row  The call.
     * @return WebhookResult|Refusal The refusal it failed with; nothing it did is kept then.
     *
     * @throws \Throwable What the database threw.
     */
    private function process(InstalledPlugin $plugin, WebhookReceiver $receiver, IncomingWebhookRow $row): WebhookResult|Refusal
    {
        if ($row->body === null) {
            return new Refusal(RefusalCode::Unexpected, 'The call\'s body was not kept.', 'A proven call keeps its body.');
        }
        $this->connections->connection()->beginTransaction();
        try {
            $outcome = $receiver->handle($row->call());
            $handed = $outcome instanceof Refusal ? $outcome : $this->reports->hand($plugin, $outcome);
            if ($handed instanceof Refusal) {
                $this->connections->connection()->rollBack();

                return $handed;
            }
            $this->rows->markProcessed($row);
            $this->connections->connection()->commit();
        } catch (\Throwable $thrown) {
            $this->connections->connection()->rollBack();

            throw $thrown;
        }

        return $outcome;
    }
}
