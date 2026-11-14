<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkKind;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use Illuminate\Database\ConnectionInterface;

/**
 * A person's password set or changed on the sign-in pages (docs/design.md SEC-20, SEC-21, MSG-2): from a
 * set-up link, from a reset link, or on the security page.
 *
 * In one transaction the password is set, every other browser's sign-in session of the person is ended
 * (their personal tokens are not, D177), every unused link of theirs is used up, so no reset link sent
 * earlier replaces the new password (R94), but the link that undoes a changed sign-in address, since
 * whoever moved the address changes the password first (R201), and the link that confirms an address for
 * messages, which proves only that a mailbox receives and signs nobody in, and, where they had a password before,
 * `password.changed` is announced, which tells them.
 */
final readonly class PasswordChanges
{
    /**
     * @param  ConnectionInterface  $database  The one transaction.
     * @param  Passwords  $passwords  Sets the password.
     * @param  SignInSessions  $sessions  Ends the other sessions.
     * @param  HookAnnouncer  $hooks  Announces the change.
     * @param  SignInLinks  $links  Uses up the person's links.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Passwords $passwords,
        private SignInSessions $sessions,
        private HookAnnouncer $hooks,
        private SignInLinks $links,
    ) {}

    /**
     * Set the person's password.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The new password, which {@see Passwords::refusalOf()} found nothing wrong with.
     * @param  ?SignInSession  $kept  The session the change was made in, which goes on; null for none.
     */
    public function change(Person $person, #[\SensitiveParameter] string $password, ?SignInSession $kept): void
    {
        $this->database->transaction(function () use ($person, $password, $kept): void {
            $hadOne = $this->passwords->has($person);
            $this->passwords->set($person, $password);
            $this->sessions->endBrowserSessionsOf($person, SignInSessionEnd::PasswordChanged, $kept);
            $this->links->useUpUnusedOf($person, LinkKind::UndoSignInAddress, LinkKind::MessageAddress);
            if ($hadOne) {
                $this->hooks->announce(HookName::PasswordChanged, ['personId' => $person->public_id]);
            }
        });
    }
}
