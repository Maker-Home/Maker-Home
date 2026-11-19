<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Requests\NoShows\NoShowReasonRequest;
use App\Http\Resources\NoShows\NoShowAppeal;
use App\Models\NoShows\NoShowAppeal as NoShowAppealRecord;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\NoShowAppealAnswers;
use App\Services\NoShows\NoShowAppeals;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Decline an appeal of a no-show that waits (docs/design.md EVT-22), with the admin's words. The person and
 * each guardian under 18 are told it was declined, and not why. It touches no block. It is decided by a
 * person.
 */
final readonly class DeclineNoShowAppeal
{
    /**
     * @param  NoShowAppeals  $appeals  Declines it.
     * @param  NoShowAppealAnswers  $answers  The answer.
     * @param  DecidingAdmin  $admin  Who declines it.
     */
    public function __construct(
        private NoShowAppeals $appeals,
        private NoShowAppealAnswers $answers,
        private DecidingAdmin $admin,
    ) {}

    /**
     * Decline it.
     *
     * @param  NoShowReasonRequest  $request  Why.
     * @param  NoShowAppealRecord  $noShowAppealId  The appeal the path names.
     * @return NoShowAppeal|Refusal A refusal with code `appealClosed` for one no longer waiting.
     */
    public function __invoke(NoShowReasonRequest $request, NoShowAppealRecord $noShowAppealId): NoShowAppeal|Refusal
    {
        $declined = $this->appeals->decline($noShowAppealId, $this->admin->of(Caller::of($request)), $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of($declined);
    }
}
