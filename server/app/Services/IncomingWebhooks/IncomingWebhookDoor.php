<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\Capabilities\IncomingCall;
use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\CallProofVerdict;
use App\Jobs\IncomingWebhooks\WorkIncomingWebhooks;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Log\LoggerInterface;

/**
 * The door of the webhook queue (docs/design.md INT-9, SEC-26, OPS-13, D164): a provider's outside
 * system calls, the provider proves the call, the call is stored, and the caller is answered at once.
 *
 * Only a provider that receives calls, fits and is not off has a door; for any other the answer is not
 * found, as for one that does not exist. A proven call, and one to be proven by asking its sender back,
 * is stored as waiting under the arrival lock of its record, so the calls about one record are numbered
 * in the order they commit, and a job that names the record is pushed in the same transaction. A refused
 * call is stored as refused, kept through the rollback of the refusal, and answered as an unproven
 * credential. Nothing of a call's body is logged (LOG-3).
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
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderRegistry $registry,
        private IncomingWebhookRows $rows,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private LoggerInterface $log,
    ) {}

    /**
     * Take one call. The caller is inside the operation's transaction.
     *
     * @param  InstalledProvider  $provider  The provider the call is to.
     * @param  IncomingCall  $call  The call, with its headers.
     * @return true|Refusal A refusal with code `notFound` for a provider with no door, `noCredential` for a
     *                      call that is not proven, `unavailable` when the provider cannot tell now.
     */
    public function receive(InstalledProvider $provider, IncomingCall $call): true|Refusal
    {
        if (! $provider->hasAddress() || $provider->recordId === null) {
            return StandardRefusals::notFound();
        }
        $receiver = $this->registry->webhookReceiver($provider);
        if ($receiver instanceof Refusal) {
            return $receiver->code === RefusalCode::Unavailable ? $receiver : StandardRefusals::notFound();
        }
        $proof = $receiver->prove($call);
        if ($proof instanceof Refusal) {
            return $proof;
        }
        if ($proof->verdict === CallProofVerdict::Refused || $proof->recordKey === null) {
            $this->rows->storeRefused($provider->recordId, $call, (string) $proof->reason);
            $this->log->warning('Incoming call refused', ['provider' => $provider->name()]);

            return new Refusal(RefusalCode::NoCredential, 'The call could not be proven.', 'The provider did not find a valid signature and a recent timestamp on the call.');
        }
        if (! $this->locks->takeForTransaction(IncomingWebhookLocks::arrival($provider->recordId, $proof->recordKey), self::ARRIVAL_WAIT_SECONDS)) {
            return new Refusal(RefusalCode::Unavailable, 'The call could not be stored just now. Try again shortly.', 'Another call about the same record was still being stored.');
        }
        $row = $this->rows->store($provider->recordId, $proof->recordKey, $call, $proof->verdict === CallProofVerdict::Proven);
        $this->jobs->dispatch(new WorkIncomingWebhooks($provider->id->value, $proof->recordKey));
        $this->log->info('Incoming call stored', ['provider' => $provider->name(), 'incomingWebhookId' => $row->publicId->value, 'proven' => $row->proven]);

        return true;
    }
}
