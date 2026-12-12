<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Contracts\People\PersonRepository;
use App\Contracts\SignInPages\SetUpLinks;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAccounts;

/**
 * Makes a person's set-up link and sends it to their sign-in address (docs/design.md MEM-4, W-4): the
 * worker of {@see SetUpLinks}. The link is made here, so its secret is never in the queue. It lands on
 * the first-party frontend whose call caused it, whose origin the job carries, else on the frontend on
 * file, or on the server's page while none is registered ({@see LinkLandings}). A person who may no
 * longer sign in, merged or suspended since, is sent nothing. A job tried again after a failure sends a
 * new link, which leaves the first one working.
 */
final class SendSetUpLink extends QueuedJob
{
    /**
     * @param  string  $personId  The person's public id.
     * @param  ?string  $askedFrom  The origin of the first-party frontend whose call caused the link; null
     *                              where none did.
     */
    public function __construct(
        public readonly string $personId,
        public readonly ?string $askedFrom = null,
    ) {}

    /**
     * Send the link, while the person may sign in.
     *
     * @param  PersonRepository  $people  Finds the person.
     * @param  SignInAccounts  $accounts  Whether they may sign in.
     * @param  LinkMessages  $messages  Makes and sends the link.
     * @param  LinkLandings  $landings  Where it lands.
     */
    public function handle(PersonRepository $people, SignInAccounts $accounts, LinkMessages $messages, LinkLandings $landings): void
    {
        $found = $people->find($this->personId);
        $person = $found === null ? null : $accounts->byKey($found->id);
        if ($person !== null) {
            $messages->sendSetUp($person, $landings->landing($this->askedFrom));
        }
    }
}
