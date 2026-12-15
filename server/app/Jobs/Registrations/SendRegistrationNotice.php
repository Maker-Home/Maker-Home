<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Registrations\RegistrationNotices;

/**
 * Sends one of the notices of a registration for a session (docs/design.md MSG-2, EVT-3): pushed in the
 * transaction that caused it, so a change rolled back leaves no job, and run in the worker, outside any
 * transaction, as the notifier needs. A notice whose transport cannot take it now throws, and the job is
 * tried again; the notifier sends nothing twice for one cause.
 */
final class SendRegistrationNotice extends QueuedJob
{
    /**
     * @param  string  $notice  The notice's key, one of {@see RegistrationNotices}'s.
     * @param  string  $registrationId  The public id of the registration it is about.
     * @param  ?string  $cause  What caused it where one registration can be told of it more than once, such as
     *                          the hook of each move of its session; null where it is told once.
     */
    public function __construct(
        public readonly string $notice,
        public readonly string $registrationId,
        public readonly ?string $cause = null,
    ) {}

    /**
     * Send it.
     *
     * @param  RegistrationNotices  $notices  Sends it.
     */
    public function handle(RegistrationNotices $notices): void
    {
        $notices->send($this->notice, $this->registrationId, $this->cause);
    }
}
