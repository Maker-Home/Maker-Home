<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\People\SignInAddressOutcome;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkKind;
use App\Models\People\SignInAddressChange;
use App\Models\SignInPages\SignInLink;
use App\Support\Audit\RecordGone;
use App\Support\SignInPages\NothingDone;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionInterface;

/**
 * The undo of a person's own change of sign-in address, pressed from the link sent to the address it
 * replaced (docs/design.md MEM-21, SEC-21, R95): whoever moved the address, the owner of the old one
 * can take it back for a set time.
 *
 * The press, in any browser, does all of it in one transaction: uses the link up; puts the old address
 * back through the people part, as a change of its own recorded as the undo, which announces
 * `signInAddress.changed`; ends every sign-in session of the person, personal tokens included, keeping
 * none; and uses up their other unused links. It works only while the change it names is the person's
 * latest change of sign-in address and the old address is nobody else's; otherwise nothing changes and
 * the link is left as it was. An undo has no undo of its own.
 */
final readonly class SignInAddressUndos
{
    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  SignInLinks  $links  Uses the links up.
     * @param  SignInAccounts  $accounts  The person the link names.
     * @param  SignInAddresses  $signInAddresses  Puts the old address back.
     * @param  SignInSessions  $sessions  Ends every session.
     */
    public function __construct(
        private ConnectionInterface $database,
        private SignInLinks $links,
        private SignInAccounts $accounts,
        private SignInAddresses $signInAddresses,
        private SignInSessions $sessions,
    ) {}

    /**
     * Undo the change an undo's link names.
     *
     * @param  SignInLink  $link  A link of the kind {@see LinkKind::UndoSignInAddress}, still usable.
     * @param  Session  $pressedIn  The browser's session of the press.
     * @return bool False when nothing changed: the link no longer works, the person may not sign in, a
     *              later change was made, or the old address is somebody else's.
     */
    public function undo(SignInLink $link, Session $pressedIn): bool
    {
        if ($link->kind !== LinkKind::UndoSignInAddress || $link->sign_in_address_change_id === null) {
            return false;
        }

        try {
            return $this->database->transaction(function () use ($link, $pressedIn): bool {
                $person = $this->accounts->byKey($link->person_id);
                $change = SignInAddressChange::query()->whereKey($link->sign_in_address_change_id)->first();
                if ($person === null || $change === null || $change->person_id !== $person->id || ! $this->links->claim($link, $pressedIn)) {
                    return false;
                }
                if ($this->signInAddresses->undoOwn($person, $change) !== SignInAddressOutcome::Changed) {
                    throw new NothingDone;
                }
                $this->sessions->endEverySessionOf($person, SignInSessionEnd::SignInAddressChanged);
                $this->links->useUpUnusedOf($person);

                return true;
            });
        } catch (NothingDone|RecordGone) {
            return false;
        }
    }
}
