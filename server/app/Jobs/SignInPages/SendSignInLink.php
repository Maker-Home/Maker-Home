<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Enums\SignInPages\LinkType;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\LinkAsks;
use App\Services\SignInPages\LinkLandings;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAccounts;

/**
 * Sends a sign-in link or a reset link to an address someone typed on the sign-in pages, when that
 * address is one a person signs in with (docs/design.md SEC-16, SEC-20).
 *
 * The page pushes this job for every address alike and answers at once, so the page does the same work
 * and says the same thing whether or not the address is on file; whether anything is sent is decided
 * here, in the worker. The link is made here too, so its secret is never in the queue. A job tried again
 * after a failure sends a new link, which leaves the first one working. An address on the do-not-send
 * list asked for from a browser that has not signed in with it is sent one link a day at most
 * ({@see LinkAsks::mayGoTo()}), decided here, so the page answers the same (MSG-6, R79). The link lands
 * where it was asked from, on the origin the job carries, as {@see LinkLandings} decides when it is sent
 * (API-13, SEC-20, R271). An address that signs nobody in is sent nothing.
 */
final class SendSignInLink extends QueuedJob
{
    /**
     * @param  string  $address  The address typed.
     * @param  LinkType  $type  {@see LinkType::SignIn} or {@see LinkType::Reset}.
     * @param  bool  $fromKnownBrowser  Whether the browser that asked had signed in with the address before.
     * @param  ?string  $askedFrom  The origin of the first-party frontend it was asked from, through its
     *                              call or by sending the browser to the server's pages; null for none.
     */
    public function __construct(
        public readonly string $address,
        public readonly LinkType $type,
        public readonly bool $fromKnownBrowser = false,
        public readonly ?string $askedFrom = null,
    ) {}

    /**
     * Send the link, when the address names a person who may sign in; otherwise send nothing.
     *
     * @param  SignInAccounts  $accounts  Who the address names.
     * @param  LinkMessages  $messages  Makes and sends the link.
     * @param  LinkAsks  $asks  Whether a listed address may be sent it.
     * @param  LinkLandings  $landings  Where it lands.
     */
    public function handle(SignInAccounts $accounts, LinkMessages $messages, LinkAsks $asks, LinkLandings $landings): void
    {
        $person = $accounts->byAddress($this->address);
        if ($person !== null && $asks->mayGoTo($this->address, $this->fromKnownBrowser)) {
            $messages->sendToSignInAddress($person, $this->type, $landings->landing($this->askedFrom));
        }
    }
}
