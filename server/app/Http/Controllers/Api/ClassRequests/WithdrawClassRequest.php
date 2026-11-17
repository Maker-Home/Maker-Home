<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ClassRequests;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\ClassRequests\WithdrawClassRequestRequest;
use App\Http\Resources\ClassRequests\ClassRequest;
use App\Models\ClassRequests\ClassRequest as ClassRequestRecord;
use App\Services\ClassRequests\ClassRequestAnswers;
use App\Services\ClassRequests\ClassRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Withdraw a class request (docs/design.md EVT-17): its person withdraws it from the portal's list of
 * requests, and it ends as withdrawn; an admin who runs events closes it from the admins' list with a
 * reason, and its person is told why. One ended already is answered as it stands.
 */
final readonly class WithdrawClassRequest
{
    /**
     * @param  ClassRequests  $requests  Withdraws it.
     * @param  ClassRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who withdraws it.
     */
    public function __construct(
        private ClassRequests $requests,
        private ClassRequestAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  WithdrawClassRequestRequest  $request  An admin's reason.
     * @param  ClassRequestRecord  $classRequestId  The request the path names.
     * @return ClassRequest|Refusal A refusal with code `malformed` for an admin who gives no reason, or a
     *                              person who gives one for their own request.
     */
    public function __invoke(WithdrawClassRequestRequest $request, ClassRequestRecord $classRequestId): ClassRequest|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        $withdrawn = $this->requests->withdraw($classRequestId, $by, $request->reason());

        return $withdrawn instanceof Refusal ? $withdrawn : $this->answers->of([$withdrawn])[0];
    }
}
