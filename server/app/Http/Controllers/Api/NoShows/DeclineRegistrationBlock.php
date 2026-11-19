<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\NoShows\RegistrationBlock as RegistrationBlockRecord;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\RegistrationBlockAnswers;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Decline a block from registering that waits (docs/design.md EVT-21), with the admin's words. Nobody is
 * told, and the no-show that called for it calls for no block again. It is decided by a person.
 */
final readonly class DeclineRegistrationBlock
{
    /**
     * @param  RegistrationBlockDecisions  $decisions  Declines it.
     * @param  RegistrationBlockAnswers  $answers  The answer.
     * @param  DecidingAdmin  $admin  Who declines it.
     */
    public function __construct(
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockAnswers $answers,
        private DecidingAdmin $admin,
    ) {}

    /**
     * Decline it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one no longer waiting.
     */
    public function __invoke(NoShowReasonRequest $request, RegistrationBlockRecord $registrationBlockId): RegistrationBlock|Refusal
    {
        $declined = $this->decisions->decline($registrationBlockId, $this->admin->of(Caller::of($request)), $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of([$declined])[0];
    }
}
