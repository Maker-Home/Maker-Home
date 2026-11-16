<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Enums\SignInPages\LinkType;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\Claims\ClaimInvitations;
use App\Services\SignInPages\LinkAsks;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Refusal;
use Psr\Log\LoggerInterface;

/**
 * Sends a sign-in link or a reset link to an address someone typed on the sign-in pages, when that
 * address is one a person signs in with (docs/design.md SEC-16, SEC-20).
 *
 * The page pushes this job for every address alike and answers at once, so the page does the same work
 * and says the same thing whether or not the address is on file; whether anything is sent is decided
 * here, in the worker. The link is made here too, so its secret is never in the queue. A job tried again
 * after a failure sends a new link, which leaves the first one working. An address on the do-not-send
 * list asked for from a browser that has not signed in with it is sent one link a day at most
 * ({@see LinkAsks::mayGoTo()}), decided here, so the page answers the same (MSG-6, R79). A link asked
 * through a first-party frontend lands where the job says, on that frontend; one asked on the server's
 * pages lands there (SEC-20, R271).
 *
 * An address that signs nobody in but is held confirmed by a record the move brought and nobody has
 * claimed yet is sent, for each such record, the invitation to claim it in place of the link, within the
 * same limits, since that person has no way to sign in until they claim (MIG-4, W-72). The page has
 * answered already and the same, so a stranger learns nothing of it (SEC-16).
 */
final class SendSignInLink extends QueuedJob
{
    /**
     * @param  string  $address  The address typed.
     * @param  LinkType  $type  {@see LinkType::SignIn} or {@see LinkType::Reset}.
     * @param  bool  $fromKnownBrowser  Whether the browser that asked had signed in with the address before.
     * @param  ?string  $landsAt  Where the link lands, for one asked through a first-party frontend; null
     *                            for the server's pages.
     */
    public function __construct(
        public readonly string $address,
        public readonly LinkType $type,
        public readonly bool $fromKnownBrowser = false,
        public readonly ?string $landsAt = null,
    ) {}

    /**
     * Send the link, when the address names a person who may sign in; otherwise invite each record not
     * yet claimed that holds the address to claim it.
     *
     * @param  SignInAccounts  $accounts  Who the address names.
     * @param  LinkMessages  $messages  Makes and sends the link.
     * @param  LinkAsks  $asks  Whether a listed address may be sent it.
     * @param  ClaimInvitations  $claims  The records not yet claimed that hold the address, and their invitations.
     * @param  LoggerInterface  $log  Notes an invitation that could not go, by the person's public id alone.
     */
    public function handle(SignInAccounts $accounts, LinkMessages $messages, LinkAsks $asks, ClaimInvitations $claims, LoggerInterface $log): void
    {
        $person = $accounts->byAddress($this->address);
        if ($person !== null) {
            if ($asks->mayGoTo($this->address, $this->fromKnownBrowser)) {
                $messages->sendToSignInAddress($person, $this->type, $this->landsAt);
            }

            return;
        }
        $unclaimed = $claims->unclaimedAt($this->address);
        if ($unclaimed === [] || ! $asks->mayGoTo($this->address, $this->fromKnownBrowser)) {
            return;
        }
        foreach ($unclaimed as $record) {
            if ($claims->invite($record) instanceof Refusal) {
                $log->info('No invitation to claim sent for a sign-in link asked: one is on its way, or none may go now', ['personId' => $record->public_id]);
            }
        }
    }
}
