<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\Notifications\Notifier;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Enums\SignInPages\LinkType;
use App\Enums\SignInPages\SecurityChange;
use App\Models\People\Person;
use App\Models\People\SignInAddressCheck;
use App\Models\SignIn\Reauthentication;
use App\Models\SignIn\SignInSession;
use App\Support\Notifications\NotificationTarget;
use App\Support\Notifications\Recipient;
use App\Support\SignInPages\IssuedLink;
use App\Support\SignInPages\SignInPagesAddresses;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * Makes a link of the sign-in pages and sends it by email (docs/design.md SEC-20, SEC-32, MEM-21,
 * SEC-59, NTF-1): the one place a link leaves in a message.
 *
 * The link is made and committed first, then sent through the notifications part outside any
 * transaction, as that part asks. The link's address is the message's one secret parameter, so the
 * message's record keeps the person's name, the organization's name and the minutes the link lives, and
 * the address is in the message alone. A sign-in, reset or reauthentication link goes to the person's sign-in
 * address; a confirming link goes to the address it confirms, a sign-in address or one for messages,
 * and nowhere else; an undo's link goes
 * to the address a person's own change replaced, carrying no name, since that address may be nobody's
 * now (R80, R95). A person with no sign-in address is sent no sign-in, reset or reauthentication link. A set-up link
 * goes to the sign-in address it sets a first password for (MEM-4, W-4). It lives for days, so its
 * message says days.
 *
 * Every link lands where it is given ({@see SignInPagesAddresses::landedAt()}), the same secret in the same
 * query field: a sign-in, reset, confirming, undo or set-up link at the landing {@see LinkLandings}
 * decides, on the first-party frontend it was asked from or else the one on file; a reauthentication's
 * link asked through a first-party frontend on that frontend, at its path for a reauthentication's link,
 * so it is never answered by the page that signs a browser in. A link given no landing lands on the
 * server's own pages: a reauthentication's link asked there, which is pressed in the browser signed in
 * there, and any while no first-party frontend is registered (API-13, SEC-20, R271).
 */
final readonly class LinkMessages
{
    /**
     * @param  SignInLinks  $links  Makes the link.
     * @param  Notifier  $notifier  Sends the message.
     * @param  SignInAddressRepository  $signInAddresses  The person's sign-in address.
     * @param  SettingsReader  $settings  The organization's name and each type's life.
     * @param  LoggerInterface  $log  The log, which never sees the link.
     * @param  PersonRepository  $people  The address a person's messages go to.
     * @param  MessageAddressAsks  $messageAddressAsks  The day's number of asks for a link that confirms an address for messages.
     */
    public function __construct(
        private SignInLinks $links,
        private Notifier $notifier,
        private SignInAddressRepository $signInAddresses,
        private SettingsReader $settings,
        private LoggerInterface $log,
        private PersonRepository $people,
        private MessageAddressAsks $messageAddressAsks,
    ) {}

    /**
     * Send a person a sign-in link, or a link that sets a new password.
     *
     * @param  Person  $person  The person, who may sign in.
     * @param  LinkType  $type  {@see LinkType::SignIn} or {@see LinkType::Reset}.
     * @param  ?string  $landsAt  Where the link lands, as {@see LinkLandings::landing()} gives it; null for
     *                            the server's page.
     *
     * @throws \InvalidArgumentException For another type.
     */
    public function sendToSignInAddress(Person $person, LinkType $type, ?string $landsAt = null): void
    {
        $key = match ($type) {
            LinkType::SignIn => SignInPagesNotices::SIGN_IN_LINK,
            LinkType::Reset => SignInPagesNotices::RESET_LINK,
            default => throw new \InvalidArgumentException('Only a sign-in link or a reset link goes to the sign-in address by itself.'),
        };
        $this->send($person, $type, $key, landsAt: $landsAt);
    }

    /**
     * Send a person an emailed link that gives a reauthentication.
     *
     * @param  Person  $person  The person whose session asked for the reauthentication.
     * @param  Reauthentication  $reauthentication  The reauthentication.
     * @param  ?string  $landsAt  Where the link lands, for one asked through a first-party frontend, as
     *                            {@see SignInPagesAddresses::frontendLanding()} gives it for
     *                            {@see SignInPagesAddresses::FRONTEND_REAUTHENTICATION_LINK}; null for the server's pages.
     *
     * @throws \InvalidArgumentException For a landing on another path than a reauthentication's.
     */
    public function sendReauthentication(Person $person, Reauthentication $reauthentication, ?string $landsAt = null): void
    {
        if ($landsAt !== null && ! str_ends_with($landsAt, SignInPagesAddresses::FRONTEND_REAUTHENTICATION_LINK)) {
            throw new \InvalidArgumentException('A reauthentication\'s link lands at the frontend\'s path for a reauthentication\'s link.');
        }
        $this->send($person, LinkType::Reauthentication, SignInPagesNotices::REAUTHENTICATION_LINK, $reauthentication, $landsAt);
    }

    /**
     * Send a person an emailed link that allows one change on the security pages, in the session that asked.
     *
     * @param  Person  $person  The person, signed in.
     * @param  SignInSession  $session  The sign-in session that asked, the only one the press counts in.
     * @param  SecurityChange  $change  The change it allows.
     */
    public function sendSecurityReauthentication(Person $person, SignInSession $session, SecurityChange $change): void
    {
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($address === null) {
            $this->log->info('No link sent: the person has no sign-in address', ['personId' => $person->public_id, 'linkType' => LinkType::SecurityReauthentication->value]);

            return;
        }
        $issued = $this->links->issue($person, LinkType::SecurityReauthentication, session: $session, securityChange: $change);
        $this->deliver(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, Recipient::personAt($person, $address), $person, LinkType::SecurityReauthentication, $issued->address, $issued->link->public_id);
    }

    /**
     * Send the link that undoes a person's own change of sign-in address to the address it replaced, once
     * the change is committed. Its message names nobody.
     *
     * @param  Person  $person  The person whose address changed.
     * @param  string  $oldAddress  The address the change replaced.
     * @param  IssuedLink  $issued  The undo's link, made in the change's transaction.
     * @param  ?string  $landsAt  Where the link lands, as {@see LinkLandings::landing()} gives it; null for
     *                            the server's page.
     */
    public function sendUndoSignInAddress(Person $person, string $oldAddress, IssuedLink $issued, ?string $landsAt): void
    {
        $days = (string) max(1, intdiv($this->settings->integer(LinkType::UndoSignInAddress->lifetimeSetting()), 86_400));
        $this->notifier->send(SignInPagesNotices::UNDO_LINK, new NotificationTarget(
            Recipient::personAt($person, $oldAddress),
            ['organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), 'days' => $days],
            ['link' => SignInPagesAddresses::landedAt($issued->address, $landsAt)],
        ), $issued->link->public_id);
        $this->log->info('Sign-in pages link passed on to be sent', ['personId' => $person->public_id, 'linkType' => LinkType::UndoSignInAddress->value, 'linkId' => $issued->link->public_id]);
    }

    /**
     * Send the link that confirms a new sign-in address, to that address.
     *
     * @param  Person  $person  The person whose sign-in address is to change.
     * @param  string  $newAddress  The new address.
     * @param  ?SignInAddressCheck  $check  The ID check, for a change made for them.
     * @param  ?SignInSession  $session  The session they asked in, for their own change.
     * @param  ?string  $landsAt  Where the link lands, as {@see LinkLandings::landing()} gives it; null for
     *                            the server's page.
     */
    public function sendSignInAddress(Person $person, string $newAddress, ?SignInAddressCheck $check, ?SignInSession $session, ?string $landsAt): void
    {
        $issued = $this->links->issue($person, LinkType::SignInAddress, newAddress: $newAddress, check: $check, session: $session);
        $this->deliver(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, Recipient::personAt($person, $newAddress), $person, LinkType::SignInAddress, SignInPagesAddresses::landedAt($issued->address, $landsAt), $issued->link->public_id);
    }

    /**
     * Send the link that confirms the address a person's messages go to, while it is not known to be
     * theirs: not their sign-in address, not confirmed. The address is read from the record now, so one
     * confirmed or removed meanwhile is sent nothing.
     *
     * @param  Person  $person  The person.
     * @param  string  $ask  The id of the ask, the same on every try of it.
     * @param  ?string  $landsAt  Where the link lands, as {@see LinkLandings::landing()} gives it; null for
     *                            the server's page.
     */
    public function sendMessageAddressWhileUnconfirmed(Person $person, string $ask, ?string $landsAt): void
    {
        $point = $this->people->getMessageEmail($person);
        if ($point === null || $point->for_sign_in || $point->confirmed_at !== null) {
            return;
        }
        $this->sendMessageAddress($person, $point->value, $ask, $landsAt);
    }

    /**
     * Send the link that confirms an address a person's messages go to, to that address. Its message
     * names nobody: the address may be somebody else's (R242). Nothing is sent past the day's number of
     * asks for such links for one person, a setting, so nobody can have the system mail address after
     * address (SEC-14), nor for an address another person signs in with (R242), which is asked after the
     * ask is counted, so it costs what any other address does and the number tells nobody who is on file
     * ({@see MessageAddressAsks}); either is logged. A try of the same ask again spends nothing more.
     *
     * @param  Person  $person  The person.
     * @param  string  $address  The address their messages go to, not yet confirmed.
     * @param  string  $ask  The id of the ask, the same on every try of it.
     * @param  ?string  $landsAt  Where the link lands, as {@see LinkLandings::landing()} gives it; null for
     *                            the server's page.
     */
    public function sendMessageAddress(Person $person, string $address, string $ask, ?string $landsAt): void
    {
        if (! $this->messageAddressAsks->within($person, $ask)) {
            $this->log->warning('No link sent: the person asked the day\'s number of links that confirm an address for messages', ['personId' => $person->public_id, 'linkType' => LinkType::MessageAddress->value]);

            return;
        }
        if ($this->signInAddresses->isSignInAddressTaken($address, $person)) {
            $this->log->info('No link sent: another person signs in with the address', ['personId' => $person->public_id, 'linkType' => LinkType::MessageAddress->value]);

            return;
        }
        $issued = $this->links->issue($person, LinkType::MessageAddress, newAddress: $address);
        $days = (string) max(1, intdiv($this->settings->integer(LinkType::MessageAddress->lifetimeSetting()), 86_400));
        $this->notifier->send(SignInPagesNotices::MESSAGE_ADDRESS_LINK, new NotificationTarget(
            Recipient::personAt($person, $address),
            ['organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), 'days' => $days],
            ['link' => SignInPagesAddresses::landedAt($issued->address, $landsAt)],
        ), $issued->link->public_id);
        $this->log->info('Sign-in pages link passed on to be sent', ['personId' => $person->public_id, 'linkType' => LinkType::MessageAddress->value, 'linkId' => $issued->link->public_id]);
    }

    /**
     * Send a person a set-up link, with which they choose a first password, to their sign-in address
     * (MEM-4, W-4). The link keeps the address it goes to, which choosing the password confirms while it
     * is still their sign-in address, since only its owner could press it. A person with no sign-in
     * address is sent nothing, and that is logged.
     *
     * @param  Person  $person  The person, who may sign in.
     * @param  ?string  $landsAt  Where the link lands, as {@see LinkLandings::landing()} gives it; null for
     *                            the server's page.
     */
    public function sendSetUp(Person $person, ?string $landsAt): void
    {
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($address === null) {
            $this->log->info('No link sent: the person has no sign-in address', ['personId' => $person->public_id, 'linkType' => LinkType::SetUp->value]);

            return;
        }
        $issued = $this->links->issue($person, LinkType::SetUp, newAddress: $address);
        $this->deliverForDays(SignInPagesNotices::SET_UP_LINK, Recipient::personAt($person, $address), $person, LinkType::SetUp, $issued, $landsAt);
    }

    /**
     * Make a link of a type and send it to the person's sign-in address.
     *
     * @param  Person  $person  The person.
     * @param  LinkType  $type  The type.
     * @param  string  $key  The notice.
     * @param  ?Reauthentication  $reauthentication  The reauthentication, for that type.
     * @param  ?string  $landsAt  Where the link lands; null for the server's pages.
     */
    private function send(Person $person, LinkType $type, string $key, ?Reauthentication $reauthentication = null, ?string $landsAt = null): void
    {
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($address === null) {
            $this->log->info('No link sent: the person has no sign-in address', ['personId' => $person->public_id, 'linkType' => $type->value]);

            return;
        }
        $issued = $this->links->issue($person, $type, $reauthentication);
        $this->deliver($key, Recipient::personAt($person, $address), $person, $type, SignInPagesAddresses::landedAt($issued->address, $landsAt), $issued->link->public_id);
    }

    /**
     * Hand the message of a link that lives for days to the notifications part.
     *
     * @param  string  $key  The notice.
     * @param  Recipient  $recipient  Where it goes.
     * @param  Person  $person  Whom it is about.
     * @param  LinkType  $type  The link's type.
     * @param  IssuedLink  $issued  The link, whose public id makes a repeat a repeat.
     * @param  ?string  $landsAt  Where the link lands; null for the server's page.
     */
    private function deliverForDays(string $key, Recipient $recipient, Person $person, LinkType $type, IssuedLink $issued, ?string $landsAt): void
    {
        $days = (string) max(1, intdiv($this->settings->integer($type->lifetimeSetting()), 86_400));
        $this->notifier->send($key, new NotificationTarget(
            $recipient,
            ['name' => $person->display_name, 'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), 'days' => $days],
            ['link' => SignInPagesAddresses::landedAt($issued->address, $landsAt)],
        ), $issued->link->public_id);
        $this->log->info('Sign-in pages link passed on to be sent', ['personId' => $person->public_id, 'linkType' => $type->value, 'linkId' => $issued->link->public_id]);
    }

    /**
     * Hand the message to the notifications part.
     *
     * @param  string  $key  The notice.
     * @param  Recipient  $recipient  Where it goes.
     * @param  Person  $person  Whom it is about.
     * @param  LinkType  $type  The link's type.
     * @param  string  $link  The link's address, with its secret.
     * @param  string  $origin  The link's public id, which makes a repeat a repeat.
     */
    private function deliver(string $key, Recipient $recipient, Person $person, LinkType $type, #[\SensitiveParameter] string $link, string $origin): void
    {
        $minutes = (string) intdiv($this->settings->integer($type->lifetimeSetting()), 60);
        $this->notifier->send($key, new NotificationTarget(
            $recipient,
            ['name' => $person->display_name, 'organization' => $this->settings->text(SystemSettings::ORGANIZATION_NAME), 'minutes' => $minutes],
            ['link' => $link],
        ), $origin);
        $this->log->info('Sign-in pages link passed on to be sent', ['personId' => $person->public_id, 'linkType' => $type->value, 'linkId' => $origin]);
    }
}
