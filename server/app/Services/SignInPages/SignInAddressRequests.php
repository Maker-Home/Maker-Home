<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\People\SignInAddressResult;
use App\Enums\SignInPages\LinkType;
use App\Jobs\SignInPages\SendSignInAddressLink;
use App\Jobs\SignInPages\SendUndoAddressLink;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\SignInSession;
use App\Models\SignInPages\SignInLink;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\RefusalResponse;
use App\Support\Audit\RecordGone;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SignInPages\NothingDone;
use App\Support\SignInPages\SignInPagesQueue;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * A new sign-in address, confirmed from that address before it replaces the old (docs/design.md MEM-21,
 * SEC-16, D119): the sign-in pages' binding of the people part's {@see SignInAddressConfirmations}, and
 * the person's own change from the security page.
 *
 * Asking pushes the job that sends the confirming link to the new address, in the asking transaction,
 * so the link goes exactly when the request (and an admin's ID check) is kept. Confirming uses the
 * link up and makes the change through the people part in one transaction: for a change made for the
 * person, with the ID check the link names, which allows one change; for their own, naming the sign-in
 * session they asked in, which is kept when their other sessions end, and only while that session is
 * still live and theirs, so a link asked from a session since ended, signed out or ended by a new
 * password changes nothing (SEC-21, SEC-29). A change made either way uses up the person's other unused
 * links in the same transaction (R94). A person's own change that replaced an address pushes, in that
 * transaction, the job that makes the link that undoes it and sends it to the old address (R95), so the
 * undo is sent once the change is committed and tried again until it is. While that undo can still be
 * pressed, a further own change is not made, and its link is left as it was (R241). An address another
 * person signs in with is asked and confirmed like any other, and its confirmation changes nothing and is
 * answered as a change, so the answer never tells who else is on file. A person's own asks are held to a
 * number a day, a setting, so one signed-in person cannot have the system mail address after address
 * (SEC-14): past it nothing is sent, the page answers the same, and the log says so.
 *
 * The confirming link and the undo's link land where {@see LinkLandings} says: on the first-party
 * frontend whose call asked or confirmed the change, an admin's for the person included
 * ({@see FirstPartyLanding}), whose origin each job carries; else on the one on file (API-13).
 */
final readonly class SignInAddressRequests implements SignInAddressConfirmations
{
    /** A day, in seconds. */
    private const int DAY = 86_400;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a confirmation and a person's own ask run in. Its default connection is asked at each call.
     * @param  Dispatcher  $jobs  Pushes the job that sends the link.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     * @param  PersonRepository  $people  Finds the person a job names.
     * @param  SignInSessionRepository  $sessions  Finds the session a job names.
     * @param  SignInAddressRepository  $signInAddresses  Makes the change.
     * @param  SignInLinks  $links  Uses the link up.
     * @param  SignInAccounts  $accounts  Finds the person a link names.
     * @param  LinkMessages  $messages  Sends the link.
     * @param  SignInAddressUndos  $undos  Whether the undo of the person's own last change can still be pressed.
     * @param  SignInLinkLimits  $linkLimits  The counts by target of a link a first-party frontend's call asks.
     * @param  RateLimiter  $limiter  Counts a person's own asks.
     * @param  SettingsReader  $settings  The day's number of them.
     * @param  AfterTransactions  $after  Writes the count outside any transaction.
     * @param  LoggerInterface  $log  Where an ask past the number is logged.
     * @param  LinkLandings  $landings  Where a link lands.
     * @param  FirstPartyLanding  $landing  The frontend whose call asks an admin's change for the person.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private PersonRepository $people,
        private SignInSessionRepository $sessions,
        private SignInAddressRepository $signInAddresses,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private LinkMessages $messages,
        private SignInAddressUndos $undos,
        private SignInLinkLimits $linkLimits,
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private AfterTransactions $after,
        private LoggerInterface $log,
        private LinkLandings $landings,
        private FirstPartyLanding $landing,
    ) {}

    /**
     * Ask the new address to confirm a change made for the person. The link lands on the frontend whose
     * call made the change ({@see FirstPartyLanding::current()}).
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInAddressCheck  $check  The ID check made for this change.
     */
    #[\Override]
    public function requestConfirmation(Person $person, string $address, SignInAddressCheck $check): true
    {
        $this->push($person, $address, $check->public_id, null, $this->landing->current());

        return true;
    }

    /**
     * Ask the new address to confirm the person's own change, made signed in with a reauthentication, in a
     * transaction of its own: the job that sends the link is pushed in it, so the link goes once the ask
     * is kept. Called inside an operation's transaction, it is a part of that one, so the server's page and
     * the operation ask it one way. While the undo of the person's last own change can still be pressed,
     * nothing is asked (R241): the refusal is decided here, for every caller.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  SignInSession  $session  The session they are signed in with.
     * @param  ?Request  $countedBy  The call of a first-party frontend, whose link is counted by its target
     *                               here once the change may be asked ({@see SignInLinkLimits::byTarget()});
     *                               null for the server's page, whose layer counted it.
     * @param  ?string  $statedOrigin  The origin the change was asked from, where the confirming link
     *                                 lands while it is a first-party frontend's ({@see LinkLandings}): of
     *                                 the frontend whose call asks it ({@see FirstPartyLanding}), or of the
     *                                 client that sent the browser to the server's page; null for none.
     * @return true|Refusal|RefusalResponse True once asked, the same for any address; a refusal with code
     *                                      `undoPending` while the undo can still be pressed; the answer
     *                                      `overLimit`, with `Retry-After`, past the numbers of links to the
     *                                      new address, for a call that is counted here.
     */
    public function askOwn(Person $person, string $address, SignInSession $session, ?Request $countedBy = null, ?string $statedOrigin = null): true|Refusal|RefusalResponse
    {
        $pending = $this->undos->ownChangeRefusal($person);
        if ($pending !== null) {
            return $pending;
        }
        if ($countedBy !== null) {
            $over = $this->linkLimits->byTarget($countedBy, $address);
            if ($over !== null) {
                return $over;
            }
        }
        $this->connections->connection()->transaction(function () use ($person, $address, $session, $statedOrigin): void {
            $key = 'signInPages:ownSignInAddressAsks:'.$person->public_id;
            if ($this->limiter->attempts($key) >= $this->settings->integer(SignInPagesSettings::OWN_SIGN_IN_ADDRESS_ASKS_PER_DAY)) {
                $this->log->warning('No link sent: the person asked the day\'s number of new sign-in addresses', ['personId' => $person->public_id, 'linkType' => LinkType::SignInAddress->value]);

                return;
            }
            $this->after->run(function () use ($key): void {
                $this->limiter->hit($key, self::DAY);
            });
            $this->push($person, $address, null, $session->public_id, $statedOrigin);
        });

        return true;
    }

    /**
     * Send the confirming link a job asks for. A person, check or session that is gone sends nothing.
     *
     * @param  string  $personId  The person's public id.
     * @param  string  $newAddress  The new address.
     * @param  ?string  $checkId  The ID check's public id.
     * @param  ?string  $signInSessionId  The sign-in session's public id.
     * @param  ?string  $statedOrigin  The origin of the first-party frontend whose call asked the change,
     *                                 the person's own or an admin's; null where none did.
     */
    public function send(string $personId, string $newAddress, ?string $checkId, ?string $signInSessionId, ?string $statedOrigin): void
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
        $session = $signInSessionId === null ? null : $this->sessions->findLive($signInSessionId);
        if ($signInSessionId !== null && $session === null) {
            return;
        }
        $this->messages->sendSignInAddress($person, $newAddress, $check, $session, $this->landings->landing($statedOrigin));
    }

    /**
     * Confirm a new sign-in address from its link, using the link up.
     *
     * @param  SignInLink  $link  A link of the type {@see LinkType::SignInAddress}, still usable.
     * @param  ?Session  $pressedIn  The browser's session of the press.
     * @param  ?string  $statedOrigin  The origin of the first-party frontend whose call confirms it, where
     *                                 the undo's link lands; null for the server's page.
     * @return bool True once confirmed, which a change to an address someone else has is too; false when
     *              the link no longer works, was not of that type, or the change cannot be made any more
     *              (the person gone, the check used, the session ended), so nothing changed.
     */
    public function confirm(SignInLink $link, ?Session $pressedIn = null, ?string $statedOrigin = null): bool
    {
        if ($link->type !== LinkType::SignInAddress || $link->new_address === null) {
            return false;
        }
        $address = $link->new_address;

        try {
            return $this->confirmed($link, $address, $pressedIn, $statedOrigin);
        } catch (NothingDone|RecordGone) {
            return false;
        }
    }

    /**
     * Make the change a confirming link asks for, in one transaction that a change refused rolls back.
     *
     * @param  SignInLink  $link  The link.
     * @param  string  $address  The new address it confirms.
     * @param  ?Session  $pressedIn  The browser's session of the press.
     * @param  ?string  $statedOrigin  The origin the undo's link lands on; null where none was stated.
     * @return bool True once the change is made; false when the link or its session no longer works.
     *
     * @throws NothingDone When the change is refused, so the link stays as it was.
     * @throws RecordGone When the person was merged into another.
     */
    private function confirmed(SignInLink $link, string $address, ?Session $pressedIn, ?string $statedOrigin): bool
    {
        return $this->connections->connection()->transaction(function () use ($link, $address, $pressedIn, $statedOrigin): bool {
            $person = $this->accounts->byKey($link->person_id);
            $session = $link->sign_in_session_id === null ? null : $this->sessions->findByRowKey($link->sign_in_session_id);
            if ($link->sign_in_address_check_id === null && $link->sign_in_session_id !== null
                && ($session === null || $person === null || $session->person_id !== $person->id || ! $this->sessions->isLive($session))) {
                return false;
            }
            if ($person === null || ! $this->links->claim($link, $pressedIn)) {
                return false;
            }
            if ($link->sign_in_address_check_id !== null) {
                $check = SignInAddressCheck::query()->whereKey($link->sign_in_address_check_id)->first();
                $outcome = $check === null ? null : $this->signInAddresses->changeAddressForAnother($person, $address, $check);
                if (! $outcome instanceof SignInAddressResult) {
                    throw new NothingDone;
                }
                if ($outcome === SignInAddressResult::Changed) {
                    $this->links->useUpUnusedOf($person);
                }

                return true;
            }
            if ($this->undos->ownChangeRefusal($person) !== null) {
                throw new NothingDone;
            }
            if ($this->signInAddresses->changeOwnAddress($person, $address, $session?->publicId()) !== SignInAddressResult::Changed) {
                return true;
            }
            $this->links->useUpUnusedOf($person);
            $change = $this->signInAddresses->findLatestChangeEndingSessions($person);
            if ($change !== null && $change->previous_address !== null) {
                $this->jobs->dispatch((new SendUndoAddressLink($change->public_id, $statedOrigin))->onQueue($this->queue->name));
            }

            return true;
        });
    }

    /**
     * Make and send the link that undoes a person's own change of sign-in address, to the address it
     * replaced, as the job pushed with the change asks. A change that is gone, or replaced no address,
     * sends nothing.
     *
     * @param  string  $changeId  The change's public id.
     * @param  ?string  $statedOrigin  The origin of the first-party frontend whose call confirmed the
     *                                 change; null where none did.
     */
    public function sendUndo(string $changeId, ?string $statedOrigin): void
    {
        $change = PublicId::fromText($changeId) instanceof Refusal ? null : SignInAddressChange::query()->where('public_id', $changeId)->first();
        $person = $change === null ? null : $this->accounts->byKey($change->person_id);
        if ($change === null || $person === null || $change->previous_address === null) {
            return;
        }
        $issued = $this->links->issue($person, LinkType::UndoSignInAddress, change: $change);
        $this->messages->sendUndoSignInAddress($person, $change->previous_address, $issued, $this->landings->landing($statedOrigin));
    }

    /**
     * Push the job that sends the link, in the caller's transaction.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The new address.
     * @param  ?string  $checkId  The ID check's public id.
     * @param  ?string  $signInSessionId  The session's public id.
     * @param  ?string  $statedOrigin  The origin of the first-party frontend whose call asked it.
     */
    private function push(Person $person, string $address, ?string $checkId, ?string $signInSessionId, ?string $statedOrigin): void
    {
        $this->jobs->dispatch((new SendSignInAddressLink($person->public_id, $address, $checkId, $signInSessionId, $statedOrigin))->onQueue($this->queue->name));
    }
}
