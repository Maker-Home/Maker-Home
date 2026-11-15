<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Enums\Memberships\PlanTerm;
use App\Enums\Services\ServiceHoldingState;
use App\Models\People\Person;
use App\Models\Services\Service;
use App\Models\Services\ServiceHolding;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use App\Models\Services\UnitRelease;

/**
 * A holding of an extra service read whole (docs/design.md SVC-4, SVC-8, SVC-12): the holding with its
 * service, its term, its unit, its holder and its payer, the facts it stands on and, where its unit was
 * found empty, that confirming, as one answer reads them together.
 */
final readonly class ServiceHoldingView
{
    /**
     * @param  ServiceHolding  $holding  The holding.
     * @param  Service  $service  Its service.
     * @param  ServiceTerm  $term  The term it is billed on.
     * @param  ?ServiceUnit  $unit  The unit it hands out; null for none.
     * @param  Person  $holder  Who holds it.
     * @param  Person  $payer  Who pays for it.
     * @param  ServiceHoldingFacts  $facts  What it stands on.
     * @param  ?UnitRelease  $release  The confirming that its unit was found empty; null while it was not.
     */
    public function __construct(
        public ServiceHolding $holding,
        public Service $service,
        public ServiceTerm $term,
        public ?ServiceUnit $unit,
        public Person $holder,
        public Person $payer,
        public ServiceHoldingFacts $facts,
        public ?UnitRelease $release,
    ) {}

    /**
     * Where it stands on a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function stateOn(string $day): ServiceHoldingState
    {
        return $this->facts->stateOn($day);
    }

    /**
     * What it is, for the payer's statement and the account page: the service, by the month or the year.
     */
    public function words(): string
    {
        return $this->service->name.($this->term->term === PlanTerm::Monthly ? ', by the month' : ', by the year').($this->unit === null ? '' : ', unit '.$this->unit->number);
    }
}
