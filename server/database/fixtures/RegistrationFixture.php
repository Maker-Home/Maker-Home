<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\Registrations;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationsMade;
use App\Support\Registrations\WaiverSigning;

/**
 * Registrations for events for tests and samples (docs/codingStandards.md, Tests), built through the
 * registrations part's own service as an operation would build them, never by writing rows: a person's
 * own registration, with children along, an admin's, and a cancel.
 *
 * The caller sets who is acting, the organization's currency, the setting that names the waiver where an
 * event asks it, and, for a registration that charges, the registrar's saved method.
 */
final readonly class RegistrationFixture
{
    /**
     * @param  Registrations  $registrations  The registrations.
     */
    public function __construct(private Registrations $registrations) {}

    /**
     * A person registered by themselves, or by the registrar given, with any children along.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who is registered.
     * @param  list<Person>  $children  Children registered along with them.
     * @param  ?Person  $registrar  Who registers; the person when null.
     * @param  ?WaiverSigning  $waiver  The waiver signed in the call; null for none.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function registered(Event $event, Person $person, array $children = [], ?Person $registrar = null, ?WaiverSigning $waiver = null): RegistrationsMade
    {
        return self::accepted($this->registrations->register(new RegistrationAsk($event, $person, $children, $registrar ?? $person, $waiver)));
    }

    /**
     * What registering a person by themselves answers, a refusal included.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who is registered.
     * @param  list<Person>  $children  Children registered along with them.
     * @param  ?WaiverSigning  $waiver  The waiver signed in the call; null for none.
     */
    public function attempt(Event $event, Person $person, array $children = [], ?WaiverSigning $waiver = null): RegistrationsMade|Refusal
    {
        return $this->registrations->register(new RegistrationAsk($event, $person, $children, $person, $waiver));
    }

    /**
     * A person an admin registered, at no charge or with an invoice left to pay.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  Who is registered.
     * @param  Person  $admin  The admin.
     * @param  bool  $withoutCharge  Whether at no charge.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function byAdmin(Event $event, Person $person, Person $admin, bool $withoutCharge = true): Registration
    {
        return self::accepted($this->registrations->register(new RegistrationAsk($event, $person, [], $admin, adminReason: 'A sample registration by an admin.', withoutCharge: $withoutCharge)))->registrations[0];
    }

    /**
     * A registration canceled by its person.
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $by  Who cancels it.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function canceled(Registration $registration, Person $by): RegistrationCanceled
    {
        return self::accepted($this->registrations->cancel($registration, $by, false, 'A sample cancel.'));
    }

    /**
     * An answer that is not a refusal.
     *
     * @template T of object
     *
     * @param  T|Refusal  $answer  The answer.
     * @return T
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("The fixture was refused: {$answer->code->value}, {$answer->devMessage}");
        }

        return $answer;
    }
}
