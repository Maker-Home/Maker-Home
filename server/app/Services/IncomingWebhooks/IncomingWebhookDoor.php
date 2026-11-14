<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\CallAnswer;
use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\NamedLock;
use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderRecords;
use App\Services\Integrations\ProviderRegistry;
use App\Services\Integrations\UnfitProviderReports;
use App\Services\RateLimits\SourceLimiter;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\IncomingWebhooks\IncomingWebhookSettings;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * The door of the webhook queue (docs/design.md INT-9, SEC-26, OPS-13, D164): a provider's outside
 * system calls, the provider proves the call, the call is stored, and the caller is answered at once.
 *
 * Only a provider that receives calls, fits and is not off has a door; for any other the answer is not
 * found, as for one that does not exist, and one an admin left in a state it is handed in that does not
 * fit is reported as a fault, so its calls are not dropped unseen ({@see UnfitProviderReports}). A body larger than the setting allows is refused as too large
 * before the provider sees it. The provider proves every other call first (SEC-26, SEC-63): a sender's
 * address is shared by all its customers, and anyone can point a sender of their own at this address,
 * so a count of unproven calls from that address never stops a call that proves itself. A proven call
 * is stored as waiting, with the headers its manifest keeps and the sender's own id for it where the
 * provider reads one, under the arrival lock of its record, so the calls about one record are numbered
 * in the order they commit, and a job that names the record is pushed in the same transaction, with the
 * address it came from. It is stored under its provider's lock on storing calls too, which a change of
 * the provider's state holds ({@see ProviderAdministration::storingCallsLock()}), and only when the
 * provider is still not off once that lock is held, so a call is never left waiting for a provider that
 * was switched off around it. A proven call whose sender's id is stored already arrived before, as a sender's
 * retry or a call played again: it is answered as taken, and is neither stored nor worked again. A call
 * to be proven by asking its sender back is stored as waiting the same way, unproven. A call that is not
 * proven, refused or to be asked back with no signature that verified, from an address past its number
 * of unproven calls a minute is answered `overLimit`, and nothing is stored or counted for it (SEC-7); a
 * call to be asked back whose signature verified is stored whatever that count (R204). Below that number a refused call
 * is stored as refused, kept through the rollback of the refusal with its body only when that is small,
 * counted as a refused credential against its address ({@see RefusedCredentialLimit}), and answered as
 * an unproven credential, or as over the limit once the address is past it.
 *
 * A proven call is answered with no body, or with the short body its receiver gave for its sender to
 * read ({@see CallAnswer}), such as the answer to an address check. The caller has proven nothing until
 * then, so it learns nothing of the provider: when the provider cannot tell
 * now, or answers with a refusal of its own, the answer is one fixed refusal that names nothing, and what
 * the provider said goes to the log. Nothing of a call's body is logged (LOG-3).
 */
final readonly class IncomingWebhookDoor
{
    /** How long storing a call waits for another call about its record to be stored, in seconds. */
    private const float ARRIVAL_WAIT_SECONDS = 5.0;

    /**
     * @param  ProviderRegistry  $registry  Hands over the provider's receiver.
     * @param  IncomingWebhookRows  $rows  The webhook queue.
     * @param  NamedLock  $locks  The arrival lock.
     * @param  Dispatcher  $jobs  Pushes the record's job.
     * @param  SettingsReader  $settings  How large a call the door takes.
     * @param  LoggerInterface  $log  The log.
     * @param  RefusedCredentialLimit  $refusedCredentials  Counts an unproven call against its address.
     * @param  ProviderRecords  $records  The provider's state once its lock on storing calls is held.
     * @param  UnfitProviderReports  $unfit  Reports a provider an admin left in a state it is handed in
     *                                       that does not fit, whose calls the door cannot take.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private LoggerInterface $log,
        private RefusedCredentialLimit $refusedCredentials,
        private ProviderRecords $records,
        private UnfitProviderReports $unfit,
    ) {}

    /**
     * Take one call. The caller is inside the operation's transaction.
     *
     * @param  InstalledProvider  $provider  The provider the call is to.
     * @param  IncomingCall  $call  The call, with its headers.
     * @param  string  $callerAddress  Where it came from, as the caller-address function gave it.
     * @return true|CallAnswer|Refusal|RefusalResponse True when it is stored, or was taken before; what to
     *                                                 answer it with when it is proven and its receiver gave an answer;
     *                                                 a refusal with code `notFound` for a provider with no door,
     *                                                 `requestTooLarge` for a body past the setting, `noCredential`
     *                                                 for a call that is not proven, `unavailable` when it cannot be
     *                                                 told now; the answer `overLimit`, with `Retry-After`, for a
     *                                                 call not proven from an address past its number of unproven calls.
     */
    public function receive(InstalledProvider $provider, IncomingCall $call, string $callerAddress): true|CallAnswer|Refusal|RefusalResponse
    {
        if (! $provider->hasAddress() || $provider->recordId === null) {
            if ($provider->receivesCalls() && $provider->unfit !== null && $provider->state->isHanded()) {
                $this->unfit->report($provider);
            }

            return StandardRefusals::notFound();
        }
        $countedAt = SourceLimiter::countedAs($callerAddress);
        $maxBytes = $this->settings->integer(IncomingWebhookSettings::MAX_BYTES);
        if (strlen($call->body) > $maxBytes) {
            $this->log->warning('Incoming call too large', ['provider' => $provider->name(), 'bytes' => strlen($call->body)]);

            return StandardRefusals::requestTooLarge($maxBytes);
        }
        $receiver = $this->registry->webhookReceiver($provider);
        if ($receiver instanceof Refusal) {
            return $receiver->code === RefusalCode::Unavailable ? $this->notNow($provider, $receiver) : StandardRefusals::notFound();
        }
        $proof = $receiver->prove($call);
        if ($proof instanceof Refusal) {
            return $this->notNow($provider, $proof);
        }
        if ($proof->verdict !== CallProofVerdict::Proven && ! ($proof->verdict === CallProofVerdict::AskBack && $proof->signed)) {
            $overLimit = $this->refusedCredentials->overLimit($callerAddress);
            if ($overLimit !== null) {
                $this->log->warning('Incoming call not taken: it is not proven and its address is over the limit of unproven calls', ['provider' => $provider->name()]);

                return $overLimit;
            }
        }
        if ($proof->verdict === CallProofVerdict::Refused || $proof->recordKey === null) {
            $this->rows->storeRefused($provider->recordId, $call, (string) $proof->reason, $countedAt);
            $this->log->warning('Incoming call refused', ['provider' => $provider->name()]);

            return $this->refusedCredentials->refusedCredential($callerAddress)
                ?? new Refusal(RefusalCode::NoCredential, 'The call could not be proven.', 'The provider did not find a valid signature and a recent timestamp on the call.');
        }
        if (! $this->locks->takeForTransaction(ProviderAdministration::storingCallsLock($provider->recordId), self::ARRIVAL_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be stored just now. Try again shortly.', 'The provider\'s state was still being changed.');
        }
        if ($this->records->stateNow($provider->recordId)?->isHanded() !== true) {
            $this->log->info('Incoming call not stored: its provider was switched off as it arrived', ['provider' => $provider->name()]);

            return StandardRefusals::notFound();
        }
        if (! $this->locks->takeForTransaction(IncomingWebhookLocks::arrival($provider->recordId, $proof->recordKey), self::ARRIVAL_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be stored just now. Try again shortly.', 'Another call about the same record was still being stored.');
        }
        $proven = $proof->verdict === CallProofVerdict::Proven;
        $senderCallId = $proven ? $proof->senderCallId : null;
        if ($senderCallId !== null && $this->rows->arrivedBefore($provider->recordId, $senderCallId)) {
            $this->log->info('Incoming call taken before: answered as taken, not stored again', ['provider' => $provider->name()]);

            return $proof->answer ?? true;
        }
        $row = $this->rows->store($provider->recordId, $proof->recordKey, $call, $proven, $provider->manifest->webhookHeaders, $countedAt, $senderCallId);
        $this->jobs->dispatch(new WorkIncomingWebhooks($provider->id->value, $proof->recordKey));
        $this->log->info('Incoming call stored', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value, 'proven' => $row->proven]);

        return $proven && $proof->answer !== null ? $proof->answer : true;
    }

    /**
     * The one answer for a call that cannot be told now, whatever the provider said, which is logged.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  Refusal  $said  What the provider, or its guard, answered.
     */
    private function notNow(InstalledProvider $provider, Refusal $said): Refusal
    {
        $this->log->warning('Incoming call not taken now', ['provider' => $provider->name(), 'code' => $said->code->value, 'reason' => $said->message, 'detail' => $said->devMessage]);

        return new Refusal(RefusalCode::Unavailable, 'The call could not be taken just now. Try again shortly.', 'The receiver could not take the call now.');
    }
}
