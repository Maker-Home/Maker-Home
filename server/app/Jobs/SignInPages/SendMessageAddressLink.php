<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Contracts\People\PersonRepository;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\LinkMessages;

/**
 * Sends a new link that confirms the address a person's messages go to, asked for again on their record
 * (docs/design.md SEC-14, R80): pushed in the asking call's transaction, and sent from the worker, where
 * no transaction holds the message back. The address is read from the record when the job runs, so one
 * confirmed or changed meanwhile is sent nothing, and the link is made here, so its secret is never in
 * the queue. It lands on the first-party frontend whose call asked it, whose origin the job carries, else
 * on the frontend on file, or on the server's page while none is registered ({@see LinkLandings}). The
 * job's own id names the ask, so a try of it again spends no more of the person's day's number.
 */
final class SendMessageAddressLink extends QueuedJob
{
    /**
     * @param  string  $personId  The public id of the person whose address it is.
     * @param  ?string  $askedFrom  The origin of the first-party frontend whose call asked it; null where
     *                              none did.
     */
    public function __construct(
        public readonly string $personId,
        public readonly ?string $askedFrom = null,
    ) {}

    /**
     * Send the link, while the address is not known to be the person's.
     *
     * @param  PersonRepository  $people  Finds the person.
     * @param  LinkMessages  $messages  Makes and sends the link.
     * @param  LinkLandings  $landings  Where it lands.
     *
     * @throws \LogicException When it is handled outside the queue, where it has no id.
     */
    public function handle(PersonRepository $people, LinkMessages $messages, LinkLandings $landings): void
    {
        $person = $people->find($this->personId);
        if ($person !== null) {
            $messages->sendMessageAddressWhileUnconfirmed($person, $this->job?->uuid() ?? throw new \LogicException('A link that confirms an address for messages is sent from a queued job.'), $landings->landing($this->askedFrom));
        }
    }
}
