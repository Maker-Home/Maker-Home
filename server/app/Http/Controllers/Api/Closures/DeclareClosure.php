<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Closures\DeclareClosureRequest;
use App\Http\Resources\Closures\Closure;
use App\Services\Closures\ClosureAnswers;
use App\Services\Closures\ClosureBook;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Declare the organization closed for a period (docs/design.md EVT-27, EVT-8, D107): in one act, each event
 * of the period the board marks is canceled as an admin's cancel does it, with everyone registered told and
 * refunded, or its instructors are asked to decide; and every member is told, with the board's
 * announcement. An event of the period left out is kept as it is.
 */
final readonly class DeclareClosure
{
    /**
     * @param  ClosureBook  $closures  Declares it.
     * @param  ClosureAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who declares it.
     */
    public function __construct(
        private ClosureBook $closures,
        private ClosureAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Declare it.
     *
     * @param  DeclareClosureRequest  $request  The period, the reason, the announcement and the events.
     * @return Closure|Refusal A refusal: `malformed` for a period that does not end after it starts or
     *                         is longer than 366 days, an event named twice, or an event with no
     *                         instructor on record to ask; `unknownReference` naming `events.N.eventId`
     *                         for an event that is not published, is canceled already or has no meeting
     *                         in the period; `eventEnded` for one that cannot be canceled, with nothing
     *                         changed.
     */
    public function __invoke(DeclareClosureRequest $request): Closure|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $declared = $this->closures->declare($request->closure(), $by);

        return $declared instanceof Refusal ? $declared : $this->answers->of([$declared])[0];
    }
}
