<?php

declare(strict_types=1);

namespace App\Jobs\SignInPages;

use App\Enums\SignInPages\LinkKind;
use App\Jobs\JobQueue\QueuedJob;
use App\Services\SignInPages\LinkMessages;
use App\Services\SignInPages\SignInAccounts;

/**
 * Sends a sign-in link or a reset link to an address someone typed on the sign-in pages, when that
 * address is one a person signs in with (docs/design.md SEC-16, SEC-20).
 *
 * The page pushes this job for every address alike and answers at once, so the page does the same work
 * and says the same thing whether or not the address is on file; whether anything is sent is decided
 * here, in the worker. The link is made here too, so its secret is never in the queue. A job tried again
 * after a failure sends a new link, which leaves the first one working.
 */
final class SendSignInLink extends QueuedJob
{
    /**
     * @param  string  $address  The address typed.
     * @param  LinkKind  $kind  {@see LinkKind::SignIn} or {@see LinkKind::Reset}.
     */
    public function __construct(
        public readonly string $address,
        public readonly LinkKind $kind,
    ) {}

    /**
     * Send the link, when the address names a person who may sign in.
     *
     * @param  SignInAccounts  $accounts  Who the address names.
     * @param  LinkMessages  $messages  Makes and sends the link.
     */
    public function handle(SignInAccounts $accounts, LinkMessages $messages): void
    {
        $person = $accounts->byAddress($this->address);
        if ($person !== null) {
            $messages->sendToSignInAddress($person, $this->kind);
        }
    }
}
