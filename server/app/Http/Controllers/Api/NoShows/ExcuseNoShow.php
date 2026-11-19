<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Http\Resources\Registrations\Registration;
use App\Models\Registrations\Registration as RegistrationRecord;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\NoShowExcuses;
use App\Services\Registrations\RegistrationAnswers;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Excuse a no-show (docs/design.md EVT-21), with the admin's words, so it counts for nothing on its
 * person's ladder: a block that waits for it is withdrawn. A repeat replaces the excuse. A block already
 * approved stays. The answer is the registration, as its read gives it. It is decided by a person.
 */
final readonly class ExcuseNoShow
{
    /**
     * @param  NoShowExcuses  $excuses  Excuses it.
     * @param  RegistrationAnswers  $answers  The answer.
     * @param  DecidingAdmin  $admin  Who excuses it.
     */
    public function __construct(
        private NoShowExcuses $excuses,
        private RegistrationAnswers $answers,
        private DecidingAdmin $admin,
    ) {}

    /**
     * Excuse it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  RegistrationRecord  $eventRegistrationId  The registration the path names.
     * @return Registration|Refusal A refusal with code `notANoShow` for a registration that is not a no-show.
     */
    public function __invoke(NoShowReasonRequest $request, RegistrationRecord $eventRegistrationId): Registration|Refusal
    {
        $excused = $this->excuses->excuse($eventRegistrationId, $this->admin->of(Caller::of($request)), $request->reason());

        return $excused instanceof Refusal ? $excused : $this->answers->registrations([$excused])[0];
    }
}
