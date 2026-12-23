<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionRepository;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\Registrations\SessionPassText;
use App\Support\SignIn\LinkSubject;

/**
 * The two single-purpose links of a registration (EVT-4, EVT-34, SEC-32), the link that manages one a
 * purchase made, which reads and cancels that registration alone, and the link that proves the address its
 * confirmation went to, which reads nothing, and the address of the page that shows a session pass (EVT-33).
 *
 * Each link is issued for the registration and goes to whoever registered it, or, for one an admin made,
 * to the person registered, whom its notice is sent to. Each works until its session ends, a canceled
 * registration's too, which it reads as canceled and cancels no more; neither signs anybody in. Each opens
 * a page of the frontend at a fixed path under the frontend's address, with the secret in its query and
 * never its path (LOG-3); opening it changes nothing, since what it does is a press on that page. A link
 * is made only in the worker that sends the message it is in, and its secret goes into that message and
 * nowhere else (MSG-8). The pass page's address is no single-purpose link: the pass is the part after `#`,
 * and the page reaches the server with nothing of it.
 */
final readonly class RegistrationLinks
{
    /** The path of the frontend's page the link that manages a registration opens. */
    public const string MANAGE_PATH = FrontendPaths::REGISTRATION_MANAGE;

    /** The path of the frontend's page the link that proves a registration's address opens. */
    public const string CONFIRM_ADDRESS_PATH = FrontendPaths::REGISTRATION_CONFIRM_ADDRESS;

    /** The path of the frontend's page that shows a session pass. */
    public const string PASS_PATH = FrontendPaths::REGISTRATION_PASS;

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the links.
     * @param  RegistrationReader  $reader  The registrations.
     * @param  SessionRepository  $sessions  Whether a session has ended.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private RegistrationReader $reader,
        private SessionRepository $sessions,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The address of a link that manages a registration, made now; null where no first-party frontend
     * is registered, or the registration is one no link is issued for.
     *
     * @param  Registration  $registration  The registration.
     */
    public function manageLink(Registration $registration): ?string
    {
        return $this->link(SinglePurposeLinkType::ManageRegistration, $registration, self::MANAGE_PATH);
    }

    /**
     * The address of a link that proves the address of a registration's confirmation, made now; null where
     * no first-party frontend is registered, or the registration is one no link is issued for.
     *
     * @param  Registration  $registration  The registration.
     */
    public function confirmAddressLink(Registration $registration): ?string
    {
        return $this->link(SinglePurposeLinkType::ConfirmRegistrationAddress, $registration, self::CONFIRM_ADDRESS_PATH);
    }

    /**
     * The address of the page that shows a registration's session pass (EVT-33): the page's
     * path under the frontend's address, the session in its query, and the pass after `#`, which a browser
     * sends to no server; null where no first-party frontend is registered.
     *
     * @param  Registration  $registration  The registration the pass is for.
     * @param  SessionPassText  $pass  The pass, made in the worker that sends it.
     */
    public function passLink(Registration $registration, SessionPassText $pass): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        $sessionId = Session::query()->whereKey($registration->session_id)->value('public_id');
        if (! $frontend->isSet() || ! is_string($sessionId)) {
            return null;
        }

        return $frontend->to(self::PASS_PATH, ['event' => $sessionId]).'#'.$pass->text();
    }

    /**
     * Whether the page of a session pass can be linked to: a first-party frontend is registered.
     */
    public function passPageLinked(): bool
    {
        return FrontendLinks::of($this->frontendHome)->isSet();
    }

    /**
     * A registration a link is issued for, with whom it goes to: whoever registered one a purchase made,
     * and the person registered for one an admin made. A registration a person made signed in has none.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function subject(string $registrationId): ?LinkSubject
    {
        $registration = $this->reader->find($registrationId);
        if ($registration === null || ($registration->purchase_id === null && $registration->reason === null)) {
            return null;
        }
        $to = Person::query()->whereKey($registration->purchase_id === null ? $registration->person_id : $registration->registered_by_person_id)->first();

        return $to === null ? null : new LinkSubject($registration, $to);
    }

    /**
     * Whether the link that manages a registration still works: its session has not ended.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function manageStands(string $registrationId): bool
    {
        $registration = $this->reader->find($registrationId);

        return $registration !== null && $this->sessionStands($registration);
    }

    /**
     * Whether the link that proves a registration's address still works: its session has not ended. A
     * second press changes nothing, so it works on after the first.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function confirmAddressStands(string $registrationId): bool
    {
        $registration = $this->reader->find($registrationId);

        return $registration !== null && $this->sessionStands($registration);
    }

    /**
     * Whether a registration's session has not ended.
     *
     * @param  Registration  $registration  The registration.
     */
    private function sessionStands(Registration $registration): bool
    {
        $session = Session::query()->whereKey($registration->session_id)->first();

        return $session !== null && ! $this->sessions->isOver($session);
    }

    /**
     * A link of a type for a registration, as the address of the page it opens.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     * @param  Registration  $registration  The registration.
     * @param  string  $path  The page's path.
     */
    private function link(SinglePurposeLinkType $type, Registration $registration, string $path): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        if (! $frontend->isSet()) {
            return null;
        }
        $secret = $this->links->issue($type, $registration->public_id);

        return $secret instanceof Refusal ? null : $frontend->to($path, ['secret' => $secret]);
    }
}
