<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\NoShows\RegistrationBlock;
use App\Models\NoShows\RegistrationBlock as RegistrationBlockRecord;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\RegistrationBlockAnswers;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Approve a block from registering that waits (docs/design.md EVT-21): it runs from now for the days its
 * no-show's step gives, to the start of the organization's day that many days on, and the person is told
 * until which day. The registrations they hold stay theirs. A block whose no-show was excused or checked in
 * since is withdrawn first, and refused as decided. It is decided by a person.
 */
final readonly class ApproveRegistrationBlock
{
    /**
     * @param  RegistrationBlockDecisions  $decisions  Approves it.
     * @param  RegistrationBlockAnswers  $answers  The answer.
     * @param  DecidingAdmin  $admin  Who approves it.
     */
    public function __construct(
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockAnswers $answers,
        private DecidingAdmin $admin,
    ) {}

    /**
     * Approve it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  RegistrationBlockRecord  $registrationBlockId  The block the path names.
     * @return RegistrationBlock|Refusal A refusal with code `registrationBlockDecided` for one no longer waiting.
     */
    public function __invoke(Request $request, RegistrationBlockRecord $registrationBlockId): RegistrationBlock|Refusal
    {
        $approved = $this->decisions->approve($registrationBlockId, $this->admin->of(Caller::of($request)));

        return $approved instanceof Refusal ? $approved : $this->answers->of([$approved])[0];
    }
}
