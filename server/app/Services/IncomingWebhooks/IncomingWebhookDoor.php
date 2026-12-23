<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingWebhook;
use App\Contracts\Capabilities\WebhookReceiver;
use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\NamedLock;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Integrations\WebhookVerificationStatus;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\GuardedWebhookReceiver;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Services\Integrations\UnfitPluginReports;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * The door of the webhook queue (INT-9, SEC-26, OPS-13): a plugin's outside system calls, the plugin
 * proves the call, the call is stored, and the caller is answered at once.
 *
 * Only a plugin that receives calls, fits and is not off has a door; any other is answered not found,
 * and one that is on and does not fit is reported as a fault ({@see UnfitPluginReports}). A body past
 * the setting is refused as too large before the plugin sees it. The plugin proves every other call
 * first (SEC-26, SEC-63), since a sender's address is shared by all its customers: a call that proves
 * itself is never stopped by the count of failures from its address, which is the incoming notification
 * class's against the caller's address ({@see FailureLimit}), left to the door by the rate limit step.
 * A call that is not proven, from an address past the class's failure number in the minute, is answered
 * `overLimit` with `Retry-After`, nothing stored or counted (SEC-7), but for one to be asked back whose
 * signature verified, which is stored whatever that count. Below that number a refused call is stored
 * refused through the rollback of the refusal, with nothing of its body, counted as a refused credential,
 * written as a `badCredential` security event, and answered as an unproven credential. A proven call, or
 * one to be proven by asking its sender back, is stored as waiting, with the headers its manifest keeps
 * and the sender's own id where the plugin reads one; a proven call whose sender's id is stored already
 * is answered as taken and neither stored nor worked again. An unproven call whose signature did not
 * verify is counted against its address as it is stored, the count taken back once its sender proves it
 * within the minute (SEC-20); its body is held to a setting of its own, and while its plugin has as many
 * unproven calls waiting as a setting allows the door answers that it cannot take it now (SEC-7). A
 * call is stored under its plugin's lock on storing calls ({@see PluginAdministration::storingCallsLock()}),
 * only while the plugin is still not off once that lock is held, and under the arrival lock of its
 * record, so the calls about one record are numbered in the order they commit, and the job that names
 * the record is pushed in the same transaction. The record is stored, queued and locked by a keyed
 * digest of the plugin's key for it ({@see IncomingWebhookRows::recordKeyOf()}), since that key can be a
 * token such as a saved card's id. Only what the receiver keeps of the body is stored, encrypted
 * ({@see WebhookReceiver::redact()}); where the receiver cannot say it now the call is answered as one
 * that cannot be taken now, so its sender sends it again, and where what it keeps of an unproven call
 * fails the card check or throws, that is the caller's doing and the call is stored refused with no
 * fault of the plugin's ({@see GuardedWebhookReceiver::redact()}). A proven call is answered with no
 * body, or the short body its receiver gave for its sender ({@see WebhookResponse}); until then the
 * caller learns nothing of the plugin, so a plugin that cannot tell now or refuses in its own words is
 * answered with one fixed refusal, and what it said goes to the log. Nothing of a call's body is logged
 * (LOG-3).
 */
final readonly class IncomingWebhookDoor
{
    /** How long storing a call waits for another call about its record to be stored, in seconds. */
    private const float ARRIVAL_WAIT_SECONDS = 5.0;

    /**
     * @param  SettingsReader  $settings  How large a call the door takes.
     * @param  FailureLimit  $failures  Asks and counts the failures of the class against a call's address.
     * @param  PluginRecords  $records  The plugin's state once its lock on storing calls is held.
     * @param  UnfitPluginReports  $unfit  Reports a plugin that is on and does not fit, whose calls the door cannot take.
     */
    public function __construct(
        private PluginRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private LoggerInterface $log,
        private FailureLimit $failures,
        private PluginRecords $records,
        private UnfitPluginReports $unfit,
    ) {}

    /**
     * Take one call. The caller is inside the operation's transaction.
     *
     * @param  string  $callerAddress  Where it came from, as the caller-address function gave it.
     * @return true|WebhookResponse|Refusal|RefusalResponse True when it is stored, or was taken before; what to
     *                                                      answer it with when it is proven and its receiver gave an answer;
     *                                                      a refusal with code `notFound` for a plugin with no door,
     *                                                      `requestTooLarge` for a body past the setting, `noCredential`
     *                                                      for a call that is not proven, `unavailable` when it cannot be
     *                                                      told now; the answer `overLimit`, with `Retry-After`, for a
     *                                                      call not proven from an address past the class's failure number.
     */
    public function receive(InstalledPlugin $plugin, IncomingWebhook $call, string $callerAddress): true|WebhookResponse|Refusal|RefusalResponse
    {
        if (! $plugin->hasUrl() || $plugin->recordId === null) {
            if ($plugin->receivesCalls() && $plugin->unfit !== null && $plugin->state === PluginState::InUse) {
                $this->unfit->report($plugin);
            }

            return StandardRefusals::notFound();
        }
        $countedAt = SourceLimiter::countedAs($callerAddress);
        $maxBytes = $this->settings->integer(IncomingWebhookSettings::MAX_BYTES);
        if (strlen($call->body) > $maxBytes) {
            $this->log->warning('Incoming call too large', ['plugin' => $plugin->name(), 'bytes' => strlen($call->body)]);

            return StandardRefusals::requestTooLarge($maxBytes);
        }
        $receiver = $this->registry->webhookReceiver($plugin);
        if ($receiver instanceof Refusal) {
            return $receiver->code === RefusalCode::Unavailable ? $this->notNow($plugin, $receiver) : StandardRefusals::notFound();
        }
        $proof = $receiver->verify($call);
        if ($proof instanceof Refusal) {
            return $this->notNow($plugin, $proof);
        }
        if ($proof->status !== WebhookVerificationStatus::Verified && ! ($proof->status === WebhookVerificationStatus::VerifyWithSender && $proof->signed)) {
            $overLimit = $this->failures->checkOverLimit(RateLimitClass::IncomingNotification, $callerAddress);
            if ($overLimit !== null) {
                $this->log->warning('Incoming call not taken: it is not proven and its address is over the limit of unproven calls', ['plugin' => $plugin->name()]);

                return $overLimit;
            }
        }
        if ($proof->status === WebhookVerificationStatus::Refused || $proof->recordKey === null) {
            return $this->refuse($plugin->recordId, $plugin, $call, (string) $proof->reason, $callerAddress);
        }
        $proven = $proof->status === WebhookVerificationStatus::Verified;
        $kept = $receiver->redact($call, $proven);
        if ($kept instanceof Refusal) {
            return ! $proven && $kept->code === RefusalCode::NoCredential
                ? $this->refuse($plugin->recordId, $plugin, $call, 'what its plugin keeps of it could not be kept.', $callerAddress)
                : $this->notNow($plugin, $kept);
        }
        $recordKey = $this->rows->recordKeyOf($proof->recordKey);
        if (! $this->locks->acquireForTransaction(PluginAdministration::storingCallsLock($plugin->recordId), self::ARRIVAL_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be stored just now. Try again shortly.', 'The plugin\'s state was still being changed.');
        }
        if ($this->records->stateNow($plugin->recordId) !== PluginState::InUse) {
            $this->log->info('Incoming call not stored: its plugin was switched off as it arrived', ['plugin' => $plugin->name()]);

            return StandardRefusals::notFound();
        }
        if (! $this->locks->acquireForTransaction(IncomingWebhookLocks::arrival($plugin->recordId, $recordKey), self::ARRIVAL_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be stored just now. Try again shortly.', 'Another call about the same record was still being stored.');
        }
        $senderCallId = $proven ? $proof->eventId : null;
        if ($senderCallId !== null && $this->rows->arrivedBefore($plugin->recordId, $senderCallId)) {
            $this->log->info('Incoming call taken before: answered as taken, not stored again', ['plugin' => $plugin->name()]);

            return $proof->response ?? true;
        }
        $counted = false;
        if (! $proven) {
            $refused = $this->unprovenRefusal($plugin, $call, $proof->signed);
            if ($refused !== null) {
                return $refused;
            }
            if (! $proof->signed) {
                $this->failures->countUnproven(RateLimitClass::IncomingNotification, $callerAddress);
                $counted = true;
            }
        }
        $row = $this->rows->store($plugin->recordId, $recordKey, $call, $kept, $proven, $plugin->manifest->webhookHeaders, $countedAt, $senderCallId, $counted);
        $this->jobs->dispatch(new WorkIncomingWebhooks($plugin->id->value, $recordKey));
        $this->log->info('Incoming call stored', ['plugin' => $plugin->name(), 'incomingWebhookId' => $row->publicId->value, 'proven' => $row->proven]);

        return $proven && $proof->response !== null ? $proof->response : true;
    }

    /**
     * Store a call refused at the door, with nothing of its body, kept through the rollback of the
     * refusal, and count it as a refused credential, a failure of the class against its address.
     *
     * @param  string  $reason  Why it was refused, in words that carry nothing of it.
     * @param  string  $callerAddress  Where it came from, as the caller-address function gave it.
     * @return Refusal|RefusalResponse A refusal with code `noCredential`; the answer `overLimit` where the
     *                                 address reached the class's failure number since it was asked.
     */
    private function refuse(int $pluginRecordId, InstalledPlugin $plugin, IncomingWebhook $call, string $reason, string $callerAddress): Refusal|RefusalResponse
    {
        $this->rows->storeRefused($pluginRecordId, $call, $reason, SourceLimiter::countedAs($callerAddress));
        $this->log->warning('Incoming call refused', ['plugin' => $plugin->name()]);

        return $this->failures->countRefusedCredential(RateLimitClass::IncomingNotification, $callerAddress)
            ?? new Refusal(RefusalCode::NoCredential, 'The call could not be proven.', 'The plugin did not find a valid signature and a recent timestamp on the call.');
    }

    /**
     * Why a call to be proven by asking its sender back is not stored: its body is past the setting for an
     * unproven call whose signature did not verify, or its plugin has as many unproven calls waiting as
     * the setting allows, when the sender is to try again later; null when it is stored.
     *
     * @param  InstalledPlugin  $plugin  One that has a record.
     * @param  bool  $signed  Whether its signature verified.
     */
    private function unprovenRefusal(InstalledPlugin $plugin, IncomingWebhook $call, bool $signed): ?Refusal
    {
        $maxBytes = $this->settings->integer(IncomingWebhookSettings::UNPROVEN_BODY_BYTES);
        if (! $signed && strlen($call->body) > $maxBytes) {
            $this->log->warning('Incoming call too large to be kept unproven', ['plugin' => $plugin->name(), 'bytes' => strlen($call->body)]);

            return StandardRefusals::requestTooLarge($maxBytes);
        }
        if ($this->rows->waitingUnproven((int) $plugin->recordId) >= $this->settings->integer(IncomingWebhookSettings::UNPROVEN_WAITING_MAX)) {
            $this->log->warning('Incoming call not taken now: its plugin has as many unproven calls waiting as it may', ['plugin' => $plugin->name()]);

            return new Refusal(RefusalCode::Unavailable, 'The call could not be taken just now. Try again shortly.', 'The plugin has as many calls waiting to be proven as the setting allows.');
        }

        return null;
    }

    /**
     * The one answer for a call that cannot be told now, whatever the plugin said, which is logged.
     *
     * @param  Refusal  $said  What the plugin, or its guard, answered.
     */
    private function notNow(InstalledPlugin $plugin, Refusal $said): Refusal
    {
        $this->log->warning('Incoming call not taken now', ['plugin' => $plugin->name(), 'code' => $said->code->value, 'reason' => $said->message, 'detail' => $said->devMessage]);

        return new Refusal(RefusalCode::Unavailable, 'The call could not be taken just now. Try again shortly.', 'The receiver could not take the call now.');
    }
}
