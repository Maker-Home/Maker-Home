<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Http\Requests\Closures\LiftClosureRequest;
use App\Http\Resources\Closures\Closure;
use App\Models\Closures\Closure as ClosureRecord;
use App\Services\Closures\ClosureAnswers;
use App\Services\Closures\ClosureBook;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Lift a closure, with the reopening announcement, which every member is sent (docs/design.md EVT-27). One
 * whose period has passed is lifted as any other; one lifted already is answered as it stands, and nobody
 * is told again. No event is restored. An integration key given the permission lifts one, and the closure
 * names the key as who lifted it (API-22); until the migration that keeps it has run, a key is refused as
 * unavailable.
 */
final readonly class LiftClosure
{
    /**
     * @param  ClosureBook  $closures  Lifts it.
     * @param  ClosureAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who lifts it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records it writes keep the key yet.
     */
    public function __construct(
        private ClosureBook $closures,
        private ClosureAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Lift it.
     *
     * @param  LiftClosureRequest  $request  The reopening announcement.
     * @param  ClosureRecord  $closureId  The closure the path names.
     * @return Closure|Refusal A refusal: `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(LiftClosureRequest $request, ClosureRecord $closureId): Closure|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $pending = $this->keyColumns->refusal($by, 'lift closures', ['closures.lifted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }

        return $this->answers->of([$this->closures->lift($closureId, $by, $request->announcement())])[0];
    }
}
