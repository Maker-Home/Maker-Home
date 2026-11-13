<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\ProviderRegistry;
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
 * found, as for one that does not exist. A body larger than the setting allows is refused as too large
 * before the provider sees it. A proven call, and one to be proven by asking its sender back, is stored
 * as waiting, with the headers its manifest keeps, under the arrival lock of its record, so the calls
 * about one record are numbered in the order they commit, and a job that names the record is pushed in
 * the same transaction. A refused call is stored as refused, kept through the rollback of the refusal
 * with its body only when that is small, and answered as an unproven credential.
 *
 * The caller has proven nothing, so it learns nothing of the provider: when the provider cannot tell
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
     */
    public function __construct(
        private ProviderRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private SettingsReader $settings,
        private LoggerInterface $log,
    ) {}

    /**
     * Take one call. The caller is inside the operation's transaction.
     *
     * @param  InstalledProvider  $provider  The provider the call is to.
     * @param  IncomingCall  $call  The call, with its headers.
     * @return true|Refusal A refusal with code `notFound` for a provider with no door, `requestTooLarge` for
     *                      a body past the setting, `noCredential` for a call that is not proven,
     *                      `unavailable` when it cannot be told now.
     */
    public function receive(InstalledProvider $provider, IncomingCall $call): true|Refusal
    {
        if (! $provider->hasAddress() || $provider->recordId === null) {
            return StandardRefusals::notFound();
        }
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
        if ($proof->verdict === CallProofVerdict::Refused || $proof->recordKey === null) {
            $this->rows->storeRefused($provider->recordId, $call, (string) $proof->reason);
            $this->log->warning('Incoming call refused', ['provider' => $provider->name()]);

            return new Refusal(RefusalCode::NoCredential, 'The call could not be proven.', 'The provider did not find a valid signature and a recent timestamp on the call.');
        }
        if (! $this->locks->takeForTransaction(IncomingWebhookLocks::arrival($provider->recordId, $proof->recordKey), self::ARRIVAL_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be stored just now. Try again shortly.', 'Another call about the same record was still being stored.');
        }
        $row = $this->rows->store($provider->recordId, $proof->recordKey, $call, $proof->verdict === CallProofVerdict::Proven, $provider->manifest->webhookHeaders);
        $this->jobs->dispatch(new WorkIncomingWebhooks($provider->id->value, $proof->recordKey));
        $this->log->info('Incoming call stored', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value, 'proven' => $row->proven]);

        return true;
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
