<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\PersonRecords;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\People\SignInAddressOutcome;
use App\Enums\SignInPages\LinkKind;
use App\Jobs\SignInPages\SendSignInAddressLink;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Support\Audit\RecordGone;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * A new sign-in address, confirmed from that address before it replaces the old (docs/design.md MEM-21,
 * SEC-16, D119): the sign-in pages' binding of the people part's {@see SignInAddressConfirmations}, and
 * the person's own change from the security page.
 *
 * Asking pushes the job that sends the confirming link to the new address, in the asking transaction,
 * so the link goes exactly when the request (and a volunteer's ID check) is kept. Confirming uses the
 * link up and makes the change through the people part in one transaction: for a change made for the
 * person, with the ID check the link names, which allows one change; for their own, naming the sign-in
 * session they asked in, which is kept when their other sessions end. An address another person signs
 * in with is asked and confirmed like any other, and its confirmation changes nothing and is answered
 * as a change, so the answer never tells who else is on file.
 */
final readonly class SignInAddressRequests implements SignInAddressConfirmations
{
    /**
     * @param  ConnectionInterface  $database  The transaction a confirmation runs in.
     * @param  Dispatcher  $jobs  Pushes the job that sends the link.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     * @param  PersonRecords  $people  Finds the person a job names.
     * @param  SignInSessions  $sessions  Finds the session a job names.
     * @param  SignInAddresses  $signInAddresses  Makes the change.
     * @param  SignInLinks  $links  Uses the link up.
     * @param  SignInAccounts  $accounts  Finds the person a link names.
     * @param  LinkMessages  $messages  Sends the link.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private PersonRecords $people,
        private SignInSessions $sessions,
        private SignInAddresses $signInAddresses,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private LinkMessages $messages,
    ) {}

    /**
     * Ask the new address to confirm a change made for the person.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInAddressCheck  $check  The ID check made for this change.
     */
    #[\Override]
    public function ask(Person $person, string $address, SignInAddressCheck $check): true
    {
        $this->push($person, $address, $check->public_id, null);

        return true;
    }

    /**
     * Ask the new address to confirm the person's own change, made signed in with a fresh proof.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInSession  $session  The session they are signed in with.
     */
    public function askOwn(Person $person, string $address, SignInSession $session): void
    {
        $this->push($person, $address, null, $session->public_id);
    }

    /**
     * Send the confirming link a job asks for. A person, check or session that is gone sends nothing.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $newAddress  The new address.
     * @param  ?string  $checkId  The ID check's public id.
     * @param  ?string  $signInSessionId  The sign-in session's public id.
     */
    public function send(string $personId, string $newAddress, ?string $checkId, ?string $signInSessionId): void
    {
        $person = $this->people->find($personId);
        if ($person === null) {
            return;
        }
        $check = null;
        if ($checkId !== null) {
            $check = PublicId::fromText($checkId) instanceof Refusal ? null : SignInAddressCheck::query()->where('public_id', $checkId)->where('person_id', $person->id)->first();
            if ($check === null) {
                return;
            }
        }
        $session = $signInSessionId === null ? null : $this->sessions->live($signInSessionId);
        if ($signInSessionId !== null && $session === null) {
            return;
        }
        $this->messages->sendSignInAddress($person, $newAddress, $check, $session);
    }

    /**
     * Confirm a new sign-in address from its link, using the link up.
     *
     * @param  SignInLink  $link  A link of the kind {@see LinkKind::SignInAddress}, still usable.
     * @return bool False when the link no longer works, was not of that kind, or the change cannot be
     *              made any more (the person gone, the check used, the session ended), so nothing changed;
     *              true when it is confirmed, which a change to an address someone else has is too.
     */
    public function confirm(SignInLink $link): bool
    {
        if ($link->kind !== LinkKind::SignInAddress || $link->new_address === null) {
            return false;
        }
        $address = $link->new_address;

        return $this->database->transaction(function () use ($link, $address): bool {
            $person = $this->accounts->byKey($link->person_id);
            if ($person === null || ! $this->links->claim($link)) {
                return false;
            }
            try {
                if ($link->sign_in_address_check_id !== null) {
                    $check = SignInAddressCheck::query()->whereKey($link->sign_in_address_check_id)->first();
                    $outcome = $check === null ? null : $this->signInAddresses->changeForAnother($person, $address, $check);

                    return $outcome instanceof SignInAddressOutcome;
                }
                $session = $link->sign_in_session_id === null ? null : SignInSession::query()->whereKey($link->sign_in_session_id)->first();
                $this->signInAddresses->changeOwn($person, $address, $session?->publicId());

                return true;
            } catch (RecordGone) {
                return false;
            }
        });
    }

    /**
     * Push the job that sends the link, in the caller's transaction.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  ?string  $checkId  The ID check's public id.
     * @param  ?string  $signInSessionId  The session's public id.
     */
    private function push(Person $person, string $address, ?string $checkId, ?string $signInSessionId): void
    {
        $this->jobs->dispatch((new SendSignInAddressLink($person->public_id, $address, $checkId, $signInSessionId))->onQueue($this->queue->name));
    }
}
