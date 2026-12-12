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
 * The door of the webhook queue (docs/design.md INT-9, SEC-26, OPS-13, D164): a plugin's outside
 * system calls, the plugin proves the call, the call is stored, and the caller is answered at once.
 *
 * Only a plugin that receives calls, fits and is not off has a door; for any other the answer is not
 * found, as for one that does not exist, and one an admin left in a state it is handed in that does not
 * fit is reported as a fault, so its calls are not dropped unseen ({@see UnfitPluginReports}). A body larger than the setting allows is refused as too large
 * before the plugin sees it. The plugin proves every other call first (SEC-26, SEC-63): a sender's
 * address is shared by all its customers, and anyone can point a sender of their own at this address,
 * so a count of failures from that address never stops a call that proves itself. The count is the
 * failures of the incoming notification class against the caller's address ({@see FailureLimit}), which
 * the rate limit step leaves to the door ({@see RateLimitClass::countsFailuresInItsOperation()}). A proven call
 * is stored as waiting, with the headers its manifest keeps and the sender's own id for it where the
 * plugin reads one, under the arrival lock of its record, so the calls about one record are numbered
 * in the order they commit, and a job that names the record is pushed in the same transaction, with the
 * address it came from. It is stored under its plugin's lock on storing calls too, which a change of
 * the plugin's state holds ({@see PluginAdministration::storingCallsLock()}), and only when the
 * plugin is still not off once that lock is held, so a call is never left waiting for a plugin that
 * was switched off around it. A proven call whose sender's id is stored already arrived before, as a sender's
 * retry or a call played again: it is answered as taken, and is neither stored nor worked again. A call
 * to be proven by asking its sender back is stored as waiting the same way, unproven, and one whose
 * signature did not verify is counted as a failure against its address as it is stored, the count taken
 * back once its sender proves it within the minute it was counted in (SEC-20); its body is held to a setting of its own, and while its plugin has as many
 * unproven calls waiting as a setting allows, the door answers that it cannot take it now, so its sender
 * tries again (SEC-7). A call that is not
 * proven, refused or to be asked back with no signature that verified, from an address past the class's
 * failure number in the minute is answered `overLimit` with `Retry-After`, and nothing is stored or
 * counted for it (SEC-7); a call to be asked back whose signature verified is stored whatever that count
 * (R204). Below that number a refused call is stored as refused, kept through the rollback of the refusal
 * with nothing of its body, counted as a refused credential, a failure of the class against its address
 * written as a `badCredential` security event, and answered as an unproven credential.
 *
 * Of a call that is stored, only what its receiver keeps of the body is stored ({@see WebhookReceiver::redact()}),
 * asked of the call as it arrived once it is proven or to be asked back, and stored encrypted; when the
 * receiver cannot say it now, the call is not stored and is answered as one that cannot be taken now, so
 * its sender sends it again. Nobody has proven the bytes of a call to be asked back: where what its
 * plugin keeps of them fails the card check, or its keep throws on them, that is the caller's doing, and
 * the call is stored refused and counted as a refused call is, with no fault of the plugin's
 * ({@see GuardedWebhookReceiver::redact()}); of a proven call it is the plugin's fault. The record a call is about is stored, queued and locked by a keyed digest of
 * the plugin's key for it ({@see IncomingWebhookRows::recordKeyOf()}), since a plugin's key can be a
 * token, such as a saved card's id; ordering and holding need only that two calls name the same record.
 *
 * A proven call is answered with no body, or with the short body its receiver gave for its sender to
 * read ({@see WebhookResponse}), such as the answer to an address check. The caller has proven nothing until
 * then, so it learns nothing of the plugin: when the plugin cannot tell
 * now, or answers with a refusal of its own, the answer is one fixed refusal that names nothing, and what
 * the plugin said goes to the log. Nothing of a call's body is logged (LOG-3).
 */
final readonly class IncomingWebhookDoor
{
    /** How long storing a call waits for another call about its record to be stored, in seconds. */
    private const float ARRIVAL_WAIT_SECONDS = 5.0;

    /**
     * @param  PluginRegistry  $registry  Hands over the plugin's receiver.
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  NamedLock  $locks  The arrival lock.
     * @param  Dispatcher  $jobs  Pushes the record's job.
     * @param  SettingsReader  $settings  How large a call the door takes.
     * @param  LoggerInterface  $log  The log.
     * @param  FailureLimit  $failures  Asks and counts the failures of the class against a call's address.
     * @param  PluginRecords  $records  The plugin's state once its lock on storing calls is held.
     * @param  UnfitPluginReports  $unfit  Reports a plugin an admin left in a state it is handed in
     *                                     that does not fit, whose calls the door cannot take.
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
     * @param  InstalledPlugin  $plugin  The plugin the call is to.
     * @param  IncomingWebhook  $call  The call, with its headers.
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
        if (! $plugin->hasAddress() || $plugin->recordId === null) {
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
     * @param  int  $pluginRecordId  The plugin's record.
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  IncomingWebhook  $call  The call.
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
     * @param  InstalledPlugin  $plugin  The plugin, which has a record.
     * @param  IncomingWebhook  $call  The call.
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
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  Refusal  $said  What the plugin, or its guard, answered.
     */
    private function notNow(InstalledPlugin $plugin, Refusal $said): Refusal
    {
        $this->log->warning('Incoming call not taken now', ['plugin' => $plugin->name(), 'code' => $said->code->value, 'reason' => $said->message, 'detail' => $said->devMessage]);

        return new Refusal(RefusalCode::Unavailable, 'The call could not be taken just now. Try again shortly.', 'The receiver could not take the call now.');
    }
}
