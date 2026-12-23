<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\Session;
use App\Support\Portal\NoShowAppealWords;

/**
 * What a form that appeals a no-show shows of it (EVT-22): the registration, read by the caller the form
 * calls with (`readRegistration`), and the day its class ended, from the class as anyone may read it
 * (`readSession`).
 *
 * The two reads take two clients, since a link's page reads the registration with the link's token and
 * the class with none. A class that cannot be read leaves the day out, and the form still works.
 */
final readonly class NoShowAppealSubjects
{
    /**
     * The registration and the day its class ended.
     *
     * @param  ApiClient  $registrations  The API the registration is read with.
     * @param  ApiClient  $sessions  The API the class is read with.
     * @return array{registration: Registration, day: ?string}|Refusal The refusal of the registration's read.
     */
    public function read(ApiClient $registrations, ApiClient $sessions, string $registrationId): array|Refusal
    {
        $registration = $registrations->readRegistration($registrationId);
        if ($registration instanceof Refusal) {
            return $registration;
        }
        $session = $sessions->readSession($registration->session->id);

        return ['registration' => $registration, 'day' => $session instanceof Session ? NoShowAppealWords::classDay($session) : null];
    }
}
