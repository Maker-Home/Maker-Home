<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Support\Refusal;
use App\Support\Registrations\ClassPassText;
use App\Support\SignIn\LinkSubject;
use App\Support\System\SystemSettings;

/**
 * The two single-purpose links of a registration (docs/design.md EVT-4, EVT-34, SEC-32): the link that
 * manages one a purchase made, which reads and cancels that one registration, and the link that proves
 * the address its confirmation went to, which reads nothing. Each is issued for the registration and goes
 * to whoever registered it, or, for one an admin made, to the person registered, whom its notice is sent
 * to. Each works until its event ends, a canceled registration's too, which it reads as canceled
 * and cancels no more. Neither signs anybody in.
 *
 * Each opens a page of the frontend, at a fixed path under the frontend's address, with the secret in its
 * query and never its path (LOG-3). Opening it changes nothing: what it does is a press on that page. A
 * link is made only in the worker that sends the message it is in, and its secret goes into that message
 * and nowhere else (R42).
 *
 * It also makes the address of the page that shows a class pass (EVT-33), which is no single-purpose link:
 * the pass itself is the part after `#`, and the page reaches the server with nothing of it.
 */
final readonly class RegistrationLinks
{
    /** The path of the frontend's page the link that manages a registration opens. */
    public const string MANAGE_PATH = '/registrations/manage';

    /** The path of the frontend's page the link that proves a registration's address opens. */
    public const string CONFIRM_ADDRESS_PATH = '/registrations/confirmAddress';

    /** The path of the frontend's page that shows a class pass. */
    public const string PASS_PATH = '/registrations/pass';

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the links.
     * @param  RegistrationReader  $reader  The registrations.
     * @param  EventRepository  $events  Whether an event has ended.
     * @param  SettingsReader  $settings  The frontend's address.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private RegistrationReader $reader,
        private EventRepository $events,
        private SettingsReader $settings,
    ) {}

    /**
     * The address of a link that manages a registration, made now; null where no frontend's address is
     * set, or the registration no longer stands.
     *
     * @param  Registration  $registration  The registration.
     */
    public function manageLink(Registration $registration): ?string
    {
        return $this->link(SinglePurposeLinkType::ManageRegistration, $registration, self::MANAGE_PATH);
    }

    /**
     * The address of a link that proves the address of a registration's confirmation, made now; null where
     * no frontend's address is set, or the registration no longer stands.
     *
     * @param  Registration  $registration  The registration.
     */
    public function confirmAddressLink(Registration $registration): ?string
    {
        return $this->link(SinglePurposeLinkType::ConfirmRegistrationAddress, $registration, self::CONFIRM_ADDRESS_PATH);
    }

    /**
     * The address of the page that shows a registration's class pass (docs/design.md EVT-33): the page's
     * path under the frontend's address, the event in its query, and the pass after `#`, which a browser
     * sends to no server; null where no frontend's address is set.
     *
     * @param  Registration  $registration  The registration the pass is for.
     * @param  ClassPassText  $pass  The pass, made in the worker that sends it.
     */
    public function passLink(Registration $registration, ClassPassText $pass): ?string
    {
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        $eventId = Event::query()->whereKey($registration->event_id)->value('public_id');
        if ($frontend === '' || ! is_string($eventId)) {
            return null;
        }

        return $frontend.self::PASS_PATH.'?event='.rawurlencode($eventId).'#'.$pass->text();
    }

    /**
     * Whether the page of a class pass can be linked to: the frontend's address is set.
     */
    public function passPageLinked(): bool
    {
        return rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/') !== '';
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
     * Whether the link that manages a registration still works: its event has not ended.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function manageStands(string $registrationId): bool
    {
        $registration = $this->reader->find($registrationId);

        return $registration !== null && $this->eventStands($registration);
    }

    /**
     * Whether the link that proves a registration's address still works: its event has not ended. A
     * second press changes nothing, so it works on after the first.
     *
     * @param  string  $registrationId  The registration's public id.
     */
    public function confirmAddressStands(string $registrationId): bool
    {
        $registration = $this->reader->find($registrationId);

        return $registration !== null && $this->eventStands($registration);
    }

    /**
     * Whether a registration's event has not ended.
     *
     * @param  Registration  $registration  The registration.
     */
    private function eventStands(Registration $registration): bool
    {
        $event = Event::query()->whereKey($registration->event_id)->first();

        return $event !== null && ! $this->events->isOver($this->events->meetingsOf([$event])[$event->id] ?? []);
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
        $frontend = rtrim($this->settings->text(SystemSettings::FRONTEND_ADDRESS), '/');
        if ($frontend === '') {
            return null;
        }
        $secret = $this->links->issue($type, $registration->public_id);

        return $secret instanceof Refusal ? null : $frontend.$path.'?secret='.rawurlencode($secret);
    }
}
