<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\Support\Portal\NoShowAppealWords;

/**
 * What a form that appeals a no-show shows of it (docs/design.md EVT-22): the registration, read by the
 * caller the form calls with (`readEventRegistration`), and the day its class ended, from the class as
 * anyone may read it (`readEvent`). The portal's modal reads both with the person's own token, and the
 * link's page the registration with the link's token and the class with none. A class that cannot be read
 * leaves the day out, and the form still works.
 */
final readonly class NoShowAppealSubjects
{
    /**
     * The registration and the day its class ended.
     *
     * @param  ApiClient  $registrations  The API the registration is read with.
     * @param  ApiClient  $events  The API the class is read with.
     * @param  string  $eventRegistrationId  The no-show's registration.
     * @return array{registration: Registration, day: ?string}|Refusal The refusal of the registration's read.
     */
    public function read(ApiClient $registrations, ApiClient $events, string $eventRegistrationId): array|Refusal
    {
        $registration = $registrations->readEventRegistration($eventRegistrationId);
        if ($registration instanceof Refusal) {
            return $registration;
        }
        $event = $events->readEvent($registration->event->id);

        return ['registration' => $registration, 'day' => $event instanceof CalendarEvent ? NoShowAppealWords::classDay($event) : null];
    }
}
