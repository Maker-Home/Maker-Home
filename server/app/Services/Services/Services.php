<?php

declare(strict_types=1);

namespace App\Services\Services;

use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Memberships\PlanTerm;
use App\Models\Services\Service;
use App\Models\Services\ServiceTerm;
use App\Services\Pricing\TaxTable;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use App\Support\Services\NewService;
use App\Support\Services\ServiceChange;
use App\Support\Services\ServiceTermPrice;
use App\Support\System\SystemSettings;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Extra services (docs/design.md SVC-1, SVC-3, PAY-67): the one place a service and the terms it is
 * offered on are made, changed, found and listed. Who may make or change one is the permission function's;
 * each change is audited.
 *
 * A service is offered on one or more terms, each a length with the price of one term of it, in the
 * organization's currency and never below nothing (the plan's decision 3). Setting the terms sets them
 * whole: each length given is offered at its price, and each length not given is taken off and kept as
 * not offered, since a holding may name it. A tax class a service names must be in the tax table. A
 * change takes the service's row for update, so two changes of one service take turns.
 */
final readonly class Services
{
    /**
     * @param  ConnectionInterface  $database  The transaction every change runs in.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  TaxTable  $taxTable  Whether a tax class named is in the table.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CursorPager $pager,
        private SettingsReader $settings,
        private TaxTable $taxTable,
    ) {}

    /**
     * Make a service with its terms.
     *
     * @param  NewService  $service  Its facts.
     * @return Service|Refusal A refusal: `currencyRefused` naming `terms` for a price in another currency
     *                         than the organization's; `unknownReference` naming `taxClassKey` for a class
     *                         the tax table does not hold.
     */
    public function create(NewService $service): Service|Refusal
    {
        $refusal = $this->termsRefusal($service->terms) ?? $this->taxClassRefusal($service->taxClassKey);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($service): Service {
            $record = new Service([
                'name' => $service->name,
                'numbered' => $service->numbered,
                'taken_by' => $service->takenBy,
                'grace_period_seconds' => $service->gracePeriodSeconds,
                'tax_class_key' => $service->taxClassKey,
                'offered' => $service->offered,
            ]);
            $record->save();
            $this->setTerms($record, $service->terms);

            return $record;
        });
    }

    /**
     * Change a service: each fact given, and nothing else. A change that changes nothing writes nothing.
     *
     * @param  Service  $service  The service; it is given the stored values after the change.
     * @param  ServiceChange  $change  What changes.
     * @return Service|Refusal A refusal: `currencyRefused` naming `terms` for a price in another currency
     *                         than the organization's; `unknownReference` naming `taxClassKey` for a class
     *                         the tax table does not hold.
     */
    public function change(Service $service, ServiceChange $change): Service|Refusal
    {
        $refusal = ($change->terms === null ? null : $this->termsRefusal($change->terms))
            ?? ($change->setsTaxClass ? $this->taxClassRefusal($change->taxClassKey) : null);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->database->transaction(function () use ($service, $change): Service {
            $stored = Service::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();
            $stored->fill(array_filter([
                'name' => $change->name,
                'taken_by' => $change->takenBy,
                'grace_period_seconds' => $change->gracePeriodSeconds,
                'offered' => $change->offered,
            ], static fn (mixed $value): bool => $value !== null));
            if ($change->setsTaxClass) {
                $stored->tax_class_key = $change->taxClassKey;
            }
            if ($stored->isDirty()) {
                $stored->save();
            }
            if ($change->terms !== null) {
                $this->setTerms($stored, $change->terms);
            }
            $service->setRawAttributes($stored->getAttributes(), true);

            return $service;
        });
    }

    /**
     * A service by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?Service
    {
        return Service::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the services, the oldest first, those not offered included.
     *
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Service>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = Service::query()->orderBy('id');

        /** @var Page<Service>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The terms of each service, monthly before yearly, those taken off included.
     *
     * @param  list<Service>  $services  The services.
     * @return array<int, list<ServiceTerm>> By the services' row keys; a service with no term has an empty list.
     */
    public function termsOf(array $services): array
    {
        $terms = [];
        foreach ($services as $service) {
            $terms[$service->id] = [];
        }
        if ($terms === []) {
            return [];
        }
        $rows = ServiceTerm::query()->whereIn('service_id', array_keys($terms))->orderBy('id')->get()->all();
        usort($rows, static fn (ServiceTerm $a, ServiceTerm $b): int => [$a->service_id, self::termOrder($a->term)] <=> [$b->service_id, self::termOrder($b->term)]);
        foreach ($rows as $row) {
            $terms[$row->service_id][] = $row;
        }

        return $terms;
    }

    /**
     * A term by its public id, with its service, or null.
     *
     * @param  string  $publicId  The term's id as it arrived.
     * @return ?array{0: ServiceTerm, 1: Service}
     */
    public function findTerm(string $publicId): ?array
    {
        $term = ServiceTerm::query()->where('public_id', $publicId)->first();
        if ($term === null) {
            return null;
        }
        $service = Service::query()->whereKey($term->service_id)->firstOrFail();

        return [$term, $service];
    }

    /**
     * Set a service's terms whole: each length given offered at its price, each other length taken off.
     * A term that does not change is not written.
     *
     * @param  Service  $service  The service, saved.
     * @param  list<ServiceTermPrice>  $terms  The terms it is offered on from now.
     */
    private function setTerms(Service $service, array $terms): void
    {
        $given = [];
        foreach ($terms as $term) {
            $given[$term->term->value] = $term;
        }
        /** @var array<string, ServiceTerm> $stored */
        $stored = [];
        foreach (ServiceTerm::query()->where('service_id', $service->id)->lockForUpdate()->get()->all() as $row) {
            $stored[$row->term->value] = $row;
        }
        foreach (PlanTerm::cases() as $length) {
            $price = $given[$length->value] ?? null;
            $row = $stored[$length->value] ?? null;
            if ($price === null) {
                if ($row !== null && $row->offered) {
                    $row->offered = false;
                    $row->save();
                }

                continue;
            }
            $row ??= new ServiceTerm(['service_id' => $service->id, 'term' => $length]);
            $row->fill(['price_amount' => $price->price->amount, 'price_currency' => $price->price->currency, 'offered' => true]);
            if ($row->isDirty()) {
                $row->save();
            }
        }
    }

    /**
     * The refusal of a price in another currency than the organization's, if one is.
     *
     * @param  list<ServiceTermPrice>  $terms  The terms.
     */
    private function termsRefusal(array $terms): ?Refusal
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach ($terms as $term) {
            if ($term->price->currency !== $currency) {
                return new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', "A price is in {$term->price->currency}, and the organization charges in {$currency}.", ['terms' => "Each price in {$currency}."]);
            }
        }

        return null;
    }

    /**
     * The refusal of a tax class the table does not hold, if it is one.
     *
     * @param  ?string  $key  The class's key; null for none.
     */
    private function taxClassRefusal(?string $key): ?Refusal
    {
        if ($key === null || $this->taxTable->findClass($key) !== null) {
            return null;
        }

        return new Refusal(RefusalCode::UnknownReference, 'There is no tax class with that key.', 'taxClassKey names no class of the tax table.', ['taxClassKey' => 'No tax class has this key.']);
    }

    /**
     * Where a length stands among the terms: monthly first.
     *
     * @param  PlanTerm  $term  The length.
     */
    private static function termOrder(PlanTerm $term): int
    {
        return (int) array_search($term, PlanTerm::cases(), true);
    }
}
