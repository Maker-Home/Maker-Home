<?php

declare(strict_types=1);

namespace App\Jobs\Recovery;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Recovery\MethodSavedNotices;

/**
 * Tell a person who was asked to save a payment method that one is saved (docs/design.md R568): pushed in
 * the transaction that saved it, and sent outside it, under the method's own origin, so it goes once. It
 * carries the method's id and nothing else.
 */
final class SendMethodSavedNotice extends QueuedJob
{
    /**
     * @param  string  $methodId  The method's public id.
     */
    public function __construct(public readonly string $methodId) {}

    /**
     * Send it.
     *
     * @param  MethodSavedNotices  $notices  Sends it.
     */
    public function handle(MethodSavedNotices $notices): void
    {
        $notices->sendSaved($this->methodId);
    }
}
