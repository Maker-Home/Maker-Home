<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\Certification;
use App\ApiClient\CertificationList;
use App\ApiClient\IncludedUnitType;
use App\ApiClient\Item;
use App\ApiClient\Plan;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\ApiClient\RoleList;
use App\ApiClient\TaxClass;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the fields of an item choose from (docs/design.md SVC-3, SVC-11, PAY-65, PAY-66), read for the item's
 * page and the new item's page: the tax classes, drawn only while at least one class of the table is taxed,
 * read where the person may read the table (readTaxTable) and an empty list where they may not, so the field
 * is drawn disabled with the kit's sentence; and for an item with numbered units, or a new one, the plans,
 * roles and certifications that may include its units without charge, each list read once
 * (`listPlans`, `listRoles`, `listCertifications`), a retired certification left out. A list the person may
 * not read (system.role.view, certifications.certification.view) is not asked for, and its type is drawn
 * disabled with words of its own. Where the person may not change the item, no list of included units is
 * read: its fields are drawn disabled, and the included rows as text.
 */
final readonly class ItemFormChoices
{
    /** The most plans, roles or certifications the rows of included units offer: the largest page the API gives. */
    private const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  A list's refusal as a person reads it.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * What the fields choose from, as the view takes it.
     *
     * @param  ?Item  $item  The item; null for a new one.
     * @param  bool  $open  Whether the person may save the fields: where not, no list of included units is read.
     * @return array{classes: ?list<TaxClass>, classesRefusal: ?ShownRefusal, mayTax: bool, included: ?array<string, array{choices: ?array<string, string>, refusal: ?ShownRefusal, denied: bool}>}
     */
    public function read(?Item $item, bool $open): array
    {
        $classes = null;
        $classesRefusal = null;
        // The tax table and the lists the included units choose from, asked together.
        $askedTable = $this->access->mayCall('readTaxTable') ? $this->pool->readTaxTable() : null;
        $choosesIncluded = ($item === null || $item->numbered) && $open;
        $askedPlans = $choosesIncluded ? $this->pool->listPlans(null, self::MOST) : null;
        $askedRoles = $choosesIncluded && $this->access->mayCall('listRoles') ? $this->pool->listRoles(null, self::MOST) : null;
        $askedCertifications = $choosesIncluded && $this->access->mayCall('listCertifications') ? $this->pool->listCertifications(limit: self::MOST) : null;
        if ($askedTable !== null) {
            $table = $askedTable->answer();
            if ($table instanceof Refusal) {
                $classesRefusal = $this->refusals->forPerson($table, 'readTaxTable');
            } elseif (array_any($table->classes, static fn (TaxClass $class): bool => $class->taxed)) {
                $classes = $table->classes;
            }
        } else {
            $classes = [];
        }
        $included = $item === null || $item->numbered ? ($askedPlans !== null ? $this->includedChoices($askedPlans->answer(), $askedRoles?->answer(), $askedCertifications?->answer()) : self::shut()) : null;

        return [
            'classes' => $classes,
            'classesRefusal' => $classesRefusal,
            'mayTax' => $this->access->mayCall('setItemTaxClass'),
            'included' => $included,
        ];
    }

    /**
     * What the rows of included units choose from where nothing is read: no list, so each row the item has is
     * drawn as text and none can be added.
     *
     * @return array<string, array{choices: null, refusal: null, denied: false}> By the type's value.
     */
    private static function shut(): array
    {
        $shut = [];
        foreach (IncludedUnitType::cases() as $type) {
            $shut[$type->value] = ['choices' => null, 'refusal' => null, 'denied' => false];
        }

        return $shut;
    }

    /**
     * What the rows of included units choose from, by type: each list by id with its names, or null with
     * its refusal where the API refused it, or with `denied` where the person may not read it.
     *
     * @param  PlanList|Refusal  $plans  The plans.
     * @param  RoleList|Refusal|null  $roles  The roles; null where the person may not list them.
     * @param  CertificationList|Refusal|null  $certifications  The certifications; null where the person may not list them.
     * @return array<string, array{choices: ?array<string, string>, refusal: ?ShownRefusal, denied: bool}> By the type's value.
     */
    private function includedChoices(PlanList|Refusal $plans, RoleList|Refusal|null $roles, CertificationList|Refusal|null $certifications): array
    {

        return [
            IncludedUnitType::Plan->value => $plans instanceof Refusal ? $this->refused($plans, 'listPlans')
                : self::listed(array_map(static fn (Plan $plan): array => [$plan->id, $plan->name], $plans->items)),
            IncludedUnitType::Role->value => match (true) {
                $roles === null => ['choices' => null, 'refusal' => null, 'denied' => true],
                $roles instanceof Refusal => $this->refused($roles, 'listRoles'),
                default => self::listed(array_map(static fn (Role $role): array => [$role->id, $role->name], $roles->items)),
            },
            IncludedUnitType::Certification->value => match (true) {
                $certifications === null => ['choices' => null, 'refusal' => null, 'denied' => true],
                $certifications instanceof Refusal => $this->refused($certifications, 'listCertifications'),
                default => self::listed(array_map(static fn (Certification $certification): array => [$certification->id, $certification->name],
                    array_values(array_filter($certifications->items, static fn (Certification $certification): bool => $certification->retiredAt === null)))),
            },
        ];
    }

    /**
     * A list's refusal, as the fieldset draws it.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation refused.
     * @return array{choices: null, refusal: ShownRefusal, denied: false}
     */
    private function refused(Refusal $refusal, string $operation): array
    {
        return ['choices' => null, 'refusal' => $this->refusals->forPerson($refusal, $operation), 'denied' => false];
    }

    /**
     * A list's records by id with their names.
     *
     * @param  list<array{string, string}>  $records  Each record's id and name.
     * @return array{choices: array<string, string>, refusal: null, denied: false}
     */
    private static function listed(array $records): array
    {
        return ['choices' => array_column($records, 1, 0), 'refusal' => null, 'denied' => false];
    }
}
