<?php

declare(strict_types=1);

namespace App\Jobs\People;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\People\ProofNotices;

/**
 * Sends the notice before a proof for a lower price runs out to the person who showed it (docs/design.md
 * MEM-23, MSG-2), once the transaction that claimed it has committed, since the notifier refuses inside
 * one. Its reason is checked as it is sent.
 */
final class SendProofNotice extends QueuedJob
{
    /**
     * @param  string  $proofId  The public id of the proof.
     */
    public function __construct(
        public readonly string $proofId,
    ) {}

    /**
     * Send it.
     *
     * @param  ProofNotices  $notices  Sends it.
     */
    public function handle(ProofNotices $notices): void
    {
        $notices->send($this->proofId);
    }
}
