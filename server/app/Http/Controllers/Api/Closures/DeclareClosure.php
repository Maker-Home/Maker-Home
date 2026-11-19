<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Closures;

use App\Http\Requests\Closures\DeclareClosureRequest;
use App\Http\Resources\Closures\Closure;
use App\Services\Closures\ClosureAnswers;
use App\Services\Closures\ClosureBook;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Declare the organization closed for a period (docs/design.md EVT-27, EVT-8, D107): in one act, each event
 * of the period the board marks is canceled as an admin's cancel does it, with everyone registered told and
 * refunded, or its instructors are asked to decide; and every member is told, with the board's
 * announcement. An event of the period left out is kept as it is. An integration key given the permission
 * declares one, and the closure, and each class it cancels with its registrations, refunds and voids, name
 * the key as who did it (API-22); until the migrations that keep it have run, a key is refused as
 * unavailable.
 */
final readonly class DeclareClosure
{
    /**
     * @param  ClosureBook  $closures  Declares it.
     * @param  ClosureAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who declares it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the records it writes keep the key yet.
     */
    public function __construct(
        private ClosureBook $closures,
        private ClosureAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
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
     *                         changed; `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(DeclareClosureRequest $request): Closure|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $pending = $this->keyColumns->refusal($by, 'declare closures', ['closures.declared_by_integration_key_id', 'event_registrations.canceled_by_integration_key_id', 'refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id', 'invoice_adjustments.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declared = $this->closures->declare($request->closure(), $by);

        return $declared instanceof Refusal ? $declared : $this->answers->of([$declared])[0];
    }
}
