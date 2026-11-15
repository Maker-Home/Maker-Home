<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddresses;
use App\Enums\SignInPages\LinkKind;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAccounts;
use Psr\Log\LoggerInterface;

/**
 * Sends a claim's link to an address a person gave of their own, from the claim's link they opened,
 * when the address that link was sent to could not be theirs (docs/design.md MIG-4, W-72, SEC-16).
 *
 * The page pushes this job for every address alike and answers at once, so it says the same whatever
 * is on file; whether anything is sent is decided here. Nothing goes to an address another person signs
 * in with, nor to a person who has a sign-in by now or may no longer sign in. The link is made here, so
 * its secret is never in the queue.
 */
final class SendClaimLink extends QueuedJob
{
    /**
     * @param  string  $personId  The person's public id.
     * @param  string  $address  The address they gave.
     */
    public function __construct(
        public readonly string $personId,
        public readonly string $address,
    ) {}

    /**
     * Send the link, where it may go.
     *
     * @param  PersonRecords  $people  Finds the person.
     * @param  SignInAccounts  $accounts  Whether they may sign in.
     * @param  SignInAddresses  $signInAddresses  Whether they have a sign-in by now.
     * @param  LinkMessages  $messages  Makes and sends the link.
     * @param  LoggerInterface  $log  Where a link not sent is noted.
     */
    public function handle(PersonRecords $people, SignInAccounts $accounts, SignInAddresses $signInAddresses, LinkMessages $messages, LoggerInterface $log): void
    {
        $found = $people->find($this->personId);
        $person = $found === null ? null : $accounts->byKey($found->id);
        if ($person === null || $signInAddresses->of($person) !== null) {
            return;
        }
        if ($signInAddresses->isTaken($this->address, $person)) {
            $log->info('No link sent: another person signs in with the address', ['personId' => $person->public_id, 'linkKind' => LinkKind::Claim->value]);

            return;
        }
        $messages->sendClaim($person, $this->address);
    }
}
