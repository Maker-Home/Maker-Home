<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Enums\Catalogue\TokenScope;
use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\Registrations\RegistrationAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a registration for an event (docs/design.md EVT-3, POR-8): the event, the person, where it stands,
 * its price and its invoice. It is its person's record: one the caller may not reach is answered not
 * found, as an id that names nothing (SEC-10). The link that manages one registration, from its
 * confirmation, reads that one registration whole but for who registered it, and so does the link that
 * appeals its no-show, which reads no step of the ladder (SEC-32, EVT-22).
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
     * @param  Request  $request  The request, which names the caller.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     */
    public function __invoke(Request $request, RegistrationRecord $eventRegistrationId): Registration
    {
        $scopes = Caller::of($request)->scopes;
        $byLink = in_array(TokenScope::ManageRegistrationLink, $scopes, true) || in_array(TokenScope::NoShowAppealLink, $scopes, true);

        return $this->answers->registrations([$eventRegistrationId], $byLink)[0];
    }
}
