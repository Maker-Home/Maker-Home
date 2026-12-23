<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\HookAnnouncer;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;

/**
 * A person's password set or changed on the sign-in pages (SEC-20, SEC-21, MSG-2): from a
 * set-up link, from a reset link, or on the security page.
 *
 * In one transaction the password is set, every other browser's sign-in session of the person is ended
 * (their personal tokens are not, API-18), every unused link of theirs is used up, so no reset link sent
 * earlier replaces the new password, but the link that undoes a changed sign-in address, since
 * whoever moved the address changes the password first, and the link that confirms an address for
 * messages, which proves only that a mailbox receives and signs nobody in, and, where they had a password before,
 * `password.changed` is announced, which tells them. A new password makes a stranger of every browser
 * that knew the person's address ({@see KnownBrowsers}); the browser that set it, where it knew the
 * address, is noted again in the same step, so it stays known.
 */
final readonly class PasswordChanges
{
    /**
     * @param  ConnectionResolverInterface  $connections  The one transaction. Its default connection is asked at each call.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Passwords $passwords,
        private SignInSessionRepository $sessions,
        private HookAnnouncer $hooks,
        private SignInLinks $links,
        private KnownBrowsers $known,
        private SignInAddressRepository $signInAddresses,
    ) {}

    /**
     * Set the person's password.
     *
     * @param  string  $password  The new password, which {@see Passwords::refusalOf()} found nothing wrong with.
     * @param  ?SignInSession  $kept  The session the change was made in, which goes on; null for none.
     */
    public function change(Person $person, #[\SensitiveParameter] string $password, ?SignInSession $kept, Request $madeIn): void
    {
        $this->connections->connection()->transaction(function () use ($person, $password, $kept, $madeIn): void {
            $hadOne = $this->passwords->has($person);
            $address = $this->signInAddresses->findForPerson($person)?->value;
            $wasKnown = $address !== null && $this->known->hasSignedInAs($madeIn, $address);
            $this->passwords->set($person, $password);
            if ($wasKnown) {
                $this->known->remember($madeIn->session(), $address);
            }
            $this->sessions->endPersonBrowserSessions($person, SignInSessionEnd::PasswordChanged, $kept);
            $this->links->useUpUnusedOf($person, LinkType::UndoSignInAddress, LinkType::MessageAddress);
            if ($hadOne) {
                $this->hooks->announce(HookName::PasswordChanged, ['personId' => $person->public_id]);
            }
        });
    }
}
