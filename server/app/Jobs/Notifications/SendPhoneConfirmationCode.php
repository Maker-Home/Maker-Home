<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Notifications\PhoneConfirmations;

/**
 * Makes the code that confirms a person's phone number and texts it (docs/design.md SEC-14, MSG-9):
 * pushed in the transaction of the ask, so an ask rolled back leaves no job, and run in the worker,
 * outside any transaction, as the notifier needs. It carries the code's id and the person's, never the
 * code, which it makes itself; a try after the code was made sends nothing more.
 */
final class SendPhoneConfirmationCode extends QueuedJob
{
    /**
     * @param  string  $codeId  The public id of the code asked for.
     * @param  string  $personId  The public id of the person it is for.
     */
    public function __construct(
        public readonly string $codeId,
        public readonly string $personId,
    ) {}

    /**
     * Make and text it.
     *
     * @param  PhoneConfirmations  $confirmations  Makes and texts it.
     */
    public function handle(PhoneConfirmations $confirmations): void
    {
        $confirmations->sendCode($this->codeId, $this->personId);
    }
}
