<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Services\ServiceTakenBy;
use App\Models\Services\Service;
use App\Models\Services\ServiceTerm;
use App\Models\Services\ServiceUnit;
use App\Services\Services\Services;
use App\Services\Services\ServiceUnits;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Services\NewService;
use App\Support\Services\ServiceTermPrice;

/**
 * Extra services, their terms and their units for tests (docs/codingStandards.md, Tests), built through
 * the services part's services as an operation would build them, never by writing rows.
 *
 * Every service's name and every unit's number carries a random tail, so what one test makes never meets
 * what another made. The caller sets who is acting and the organization's currency, which every price
 * here is in.
 */
final readonly class ServiceFixture
{
    /**
     * @param  Services  $services  The services.
     * @param  ServiceUnits  $units  The units.
     * @param  RandomSource  $random  The tail of every name and number.
     */
    public function __construct(
        private Services $services,
        private ServiceUnits $units,
        private RandomSource $random,
    ) {}

    /**
     * A service offered by the year, and by the month where a monthly price is given.
     *
     * @param  int  $yearly  The price of a year, in minor units.
     * @param  ?int  $monthly  The price of a month; null for no monthly term.
     * @param  bool  $numbered  Whether it hands out numbered units.
     * @param  ServiceTakenBy  $takenBy  Who may take it.
     * @param  ?string  $taxClassKey  The tax class its lines are set apart in, through the tax table on a
     *                                sample accountant's advice; null for its type's.
     * @param  string  $currency  The currency of its prices: the organization's.
     */
    public function service(int $yearly = 6000, ?int $monthly = null, bool $numbered = true, ServiceTakenBy $takenBy = ServiceTakenBy::MembersInGoodStanding, ?string $taxClassKey = null, string $currency = 'USD'): Service
    {
        $terms = [new ServiceTermPrice(PlanTerm::Yearly, new Money($yearly, $currency))];
        if ($monthly !== null) {
            array_unshift($terms, new ServiceTermPrice(PlanTerm::Monthly, new Money($monthly, $currency)));
        }

        $service = $this->accepted($this->services->create(new NewService('Sample service '.bin2hex($this->random->bytes(4)), $terms, $numbered, $takenBy, 1_209_600, true)));

        return $taxClassKey === null ? $service : $this->accepted($this->services->setTaxClass($service, $taxClassKey, PricingFixture::ADVICE));
    }

    /**
     * A unit added to a service.
     *
     * @param  Service  $service  The service, one that hands out numbered units.
     * @param  ?string  $number  Its number; a random one when null.
     */
    public function unit(Service $service, ?string $number = null): ServiceUnit
    {
        return $this->accepted($this->units->add($service, $number ?? 'U-'.bin2hex($this->random->bytes(3)), 'The sample rack'));
    }

    /**
     * A term a service is offered on.
     *
     * @param  Service  $service  The service.
     * @param  PlanTerm  $length  The term's length.
     *
     * @throws \LogicException When the service has no term of that length.
     */
    public function term(Service $service, PlanTerm $length): ServiceTerm
    {
        foreach ($this->services->termsOf([$service])[$service->id] as $term) {
            if ($term->term === $length) {
                return $term;
            }
        }
        throw new \LogicException("The service has no {$length->value} term.");
    }

    /**
     * The record a service answered, where it did not refuse.
     *
     * @template TRecord of object
     *
     * @param  TRecord|Refusal  $answer  The answer.
     * @return TRecord
     *
     * @throws \LogicException When the answer is a refusal.
     */
    private function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("The fixture was refused: {$answer->code->value}, {$answer->devMessage}");
        }

        return $answer;
    }
}
