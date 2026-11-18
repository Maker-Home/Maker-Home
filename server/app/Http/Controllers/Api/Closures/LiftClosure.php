<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\Closures\LiftClosureRequest;
use App\Http\Resources\Closures\Closure;
use App\Models\Closures\Closure as ClosureRecord;
use App\Services\Closures\ClosureAnswers;
use App\Services\Closures\ClosureBook;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Lift a closure, with the reopening announcement, which every member is sent (docs/design.md EVT-27). One
 * whose period has passed is lifted as any other; one lifted already is answered as it stands, and nobody
 * is told again. No event is restored.
 */
final readonly class LiftClosure
{
    /**
     * @param  ClosureBook  $closures  Lifts it.
     * @param  ClosureAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who lifts it.
     */
    public function __construct(
        private ClosureBook $closures,
        private ClosureAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Lift it.
     *
     * @param  LiftClosureRequest  $request  The reopening announcement.
     * @param  ClosureRecord  $closureId  The closure the path names.
     */
    public function __invoke(LiftClosureRequest $request, ClosureRecord $closureId): Closure|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }

        return $this->answers->of([$this->closures->lift($closureId, $by, $request->announcement())])[0];
    }
}
