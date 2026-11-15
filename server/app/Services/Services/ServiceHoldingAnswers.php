<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Enums\Services\ServiceHoldingState;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\ServiceHoldings\ServiceHolding as ServiceHoldingAnswer;
use App\Http\Resources\ServiceHoldings\ServiceHoldingTaken;
use App\Http\Resources\ServiceHoldings\ServiceUnitHolding;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceUnit;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Support\Services\ServiceHoldingView;
use App\Support\Services\ServiceTaken;

/**
 * The answers of the holdings operations, each read with what it carries: a holding read whole as it
 * stands today, a page read together, a take with its charge, and a unit with the holding that holds it.
 * Which of it a caller is given is the answer writer's, by the visibility classes of the people it names.
 */
final readonly class ServiceHoldingAnswers
{
    /**
     * @param  ServiceHoldingReader  $reader  The holdings read whole.
     * @param  ServiceAnswers  $services  The answer for a unit.
     * @param  PaymentsReader  $payments  A take's charge.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private ServiceHoldingReader $reader,
        private ServiceAnswers $services,
        private PaymentsReader $payments,
        private MembershipDays $days,
    ) {}

    /**
     * The answers for holdings, in the order given.
     *
     * @param  list<ServiceHolding>  $holdings  The holdings.
     * @return list<ServiceHoldingAnswer>
     */
    public function holdings(array $holdings): array
    {
        $today = $this->days->today();

        return array_map(static fn (ServiceHoldingView $view): ServiceHoldingAnswer => ServiceHoldingAnswer::of($view, $today), $this->reader->views($holdings));
    }

    /**
     * The answer for one holding.
     *
     * @param  ServiceHolding  $holding  The holding.
     */
    public function holding(ServiceHolding $holding): ServiceHoldingAnswer
    {
        return $this->holdings([$holding])[0];
    }

    /**
     * The answer for a take.
     *
     * @param  ServiceTaken  $taken  The take.
     */
    public function taken(ServiceTaken $taken): ServiceHoldingTaken
    {
        return new ServiceHoldingTaken(
            $this->holding($taken->holding),
            $taken->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($taken->charge)),
        );
    }

    /**
     * The answer for a unit, with the holding that holds it.
     *
     * @param  ServiceUnit  $unit  The unit.
     */
    public function unit(ServiceUnit $unit): ServiceUnitHolding
    {
        $holding = $this->reader->holdingOfUnit($unit);
        $answer = $holding === null ? null : $this->holding($holding);

        return new ServiceUnitHolding($this->services->unit($unit), $answer, $answer !== null && $answer->state === ServiceHoldingState::Active && $answer->paidThrough !== null);
    }
}
