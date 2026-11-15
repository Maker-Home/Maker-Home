<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\Registrations\RegistrationAnswers;

/**
 * Read a registration for an event (docs/design.md EVT-3, POR-8): the event, the person, where it stands,
 * its price and its invoice. It is its person's record: one the caller may not reach is answered not
 * found, as an id that names nothing (SEC-10).
 */
final readonly class ReadEventRegistration
{
    /**
     * @param  RegistrationAnswers  $answers  The answer.
     */
    public function __construct(private RegistrationAnswers $answers) {}

    /**
     * The registration.
     *
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     */
    public function __invoke(RegistrationRecord $eventRegistrationId): Registration
    {
        return $this->answers->registrations([$eventRegistrationId])[0];
    }
}
