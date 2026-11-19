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
 * End a block from registering that holds now, before it runs out (docs/design.md EVT-21), with the
 * admin's words: it ends now, and the person is told they can register again. It is decided by a person.
 */
final readonly class EndRegistrationBlock
{
    /**
     * @param  RegistrationBlockDecisions  $decisions  Ends it.
     * @param  RegistrationBlockAnswers  $answers  The answer.
     * @param  DecidingAdmin  $admin  Who ends it.
     */
    public function __construct(
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockAnswers $answers,
        private DecidingAdmin $admin,
    ) {}

    /**
     * End it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one that does not hold now.
     */
    public function __invoke(NoShowReasonRequest $request, RegistrationBlockRecord $registrationBlockId): RegistrationBlock|Refusal
    {
        $ended = $this->decisions->end($registrationBlockId, $this->admin->of(Caller::of($request)), $request->reason());

        return $ended instanceof Refusal ? $ended : $this->answers->of([$ended])[0];
    }
}
