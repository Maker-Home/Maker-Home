<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationAsk;
use App\Support\Registrations\RegistrationCanceled;
use App\Support\Registrations\RegistrationsMade;

/**
 * Registrations for sessions for tests and samples (docs/codingStandards.md, Tests), built through the
 * registrations part's own service as an operation would build them, never by writing rows: a person's
 * own registration, with children along, an admin's, and a cancel.
 *
 * The caller sets who is acting, the organization's currency, the setting that names the agreement where an
 * session asks it, and, for a registration that charges, the registrar's saved method.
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
     * @param  Session  $session  The session.
     * @param  Person  $person  Who is registered.
     * @param  list<Person>  $children  Children registered along with them.
     * @param  ?Person  $registrar  Who registers; the person when null.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function registered(Session $session, Person $person, array $children = [], ?Person $registrar = null): RegistrationsMade
    {
        return self::accepted($this->registrations->register(new RegistrationAsk($session, $person, $children, $registrar ?? $person)));
    }

    /**
     * What registering a person by themselves answers, a refusal included.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who is registered.
     * @param  list<Person>  $children  Children registered along with them.
     */
    public function attempt(Session $session, Person $person, array $children = []): RegistrationsMade|Refusal
    {
        return $this->registrations->register(new RegistrationAsk($session, $person, $children, $person));
    }

    /**
     * A person an admin registered, at no charge or with an invoice left to pay.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  Who is registered.
     * @param  Person  $admin  The admin.
     * @param  bool  $withoutCharge  Whether at no charge.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function byAdmin(Session $session, Person $person, Person $admin, bool $withoutCharge = true): Registration
    {
        return self::accepted($this->registrations->register(new RegistrationAsk($session, $person, [], $admin, adminReason: 'A sample registration by an admin.', withoutCharge: $withoutCharge)))->registrations[0];
    }

    /**
     * A registration canceled by its person, with the registrations linked to it (CERT-5, EVT-7).
     *
     * @param  Registration  $registration  The registration.
     * @param  Person  $by  Who cancels it.
     *
     * @throws \LogicException When the part refuses it.
     */
    public function canceled(Registration $registration, Person $by): RegistrationCanceled
    {
        return self::accepted($this->registrations->cancel($registration, ActedBy::person($by), false, 'A sample cancel.', true));
    }

    /**
     * An answer that is not a refusal.
     *
     * @template T of object
     *
     * @param  T|Refusal  $result  The answer.
     * @return T
     *
     * @throws \LogicException When it is a refusal.
     */
    private static function accepted(object $result): object
    {
        if ($result instanceof Refusal) {
            throw new \LogicException("The fixture was refused: {$result->code->value}, {$result->devMessage}");
        }

        return $result;
    }
}
