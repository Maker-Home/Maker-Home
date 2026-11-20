<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\Certification;
use App\ApiClient\IncludedUnitType;
use App\ApiClient\PermissionKey;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\ApiClient\Role;
use App\ApiClient\TaxClass;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/store/new` and `GET /admin/store/{itemId}/edit`: the form that adds an item or edits one
 * (docs/design.md SVC-1, SVC-3, POR-20, PAY-18): its name and description, whether it is a donation, who can
 * buy it, whether it has numbered units, its prices, its grace in days, its tax class and whether it is
 * offered in the Store. Whether it is a donation and whether it has numbered units are asked of a new one
 * alone, since they never change. Every amount is in the organization's currency, read from the
 * organization. The tax class is asked only while at least one class of the table is taxed (PAY-65, PAY-66),
 * and never of a donation. It is drawn disabled, with the kit's sentence, for a person who may not set it:
 * with its classes where they may read the table (readTaxTable), and empty where they may not. An
 * item with numbered units, or a new one, also has the plans, roles and certifications that include its units
 * without charge (SVC-11), each row's record chosen from what `listPlans`, `listRoles` and `listCertifications`
 * give the caller, each read once, a retired certification left out. A list the person may not read
 * (system.role.view, certifications.certification.view) is not asked for, and its type is drawn disabled
 * with words of its own. An edit starts from the item as readItem gives it. The list opens it in a modal, and
 * it is a page of its own with script off.
 */
final readonly class ShowItemForm
{
    /** The most plans, roles or certifications the rows of included units offer: the largest page the API gives. */
    private const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  OrganizationTime  $organization  The organization's currency.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  The tax table's refusal as a person reads it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private OrganizationTime $organization,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  ?string  $itemId  The item edited, from the path; null for a new one.
     */
    public function __invoke(?string $itemId = null): Response
    {
        $item = null;
        if ($itemId !== null) {
            $item = $this->api->readItem($itemId);
            if ($item instanceof Refusal) {
                return $this->pages->refusedPage($item, 'readItem', 'Edit item');
            }
        }
        $classes = null;
        $classesRefusal = null;
        if ($item?->donation !== true) {
            if ($this->access->holds(PermissionKey::MoneyTaxTableManage) || $this->access->holds(PermissionKey::MoneyTaxTableView)) {
                $table = $this->api->readTaxTable();
                if ($table instanceof Refusal) {
                    $classesRefusal = $this->refusals->forPerson($table, 'readTaxTable');
                } elseif (array_any($table->classes, static fn (TaxClass $class): bool => $class->taxed)) {
                    $classes = $table->classes;
                }
            } else {
                $classes = [];
            }
        }

        $included = $item === null || $item->numbered ? $this->includedChoices() : null;

        return new Response($this->views->make('admin.store.form', [
            'item' => $item,
            'currency' => $this->organization->organization()?->currency,
            'classes' => $classes,
            'classesRefusal' => $classesRefusal,
            'mayTax' => $this->access->holds(PermissionKey::MoneyTaxTableManage),
            'included' => $included,
        ])->render());
    }

    /**
     * What the rows of included units choose from, by type: each list by id with its names, or null with
     * its refusal where the API refused it, or with `denied` where the person may not read it.
     *
     * @return array<string, array{choices: ?array<string, string>, refusal: ?ShownRefusal, denied: bool}> By the type's value.
     */
    private function includedChoices(): array
    {
        $plans = $this->api->listPlans(null, self::MOST);
        $roles = $this->access->holds(PermissionKey::SystemRoleView) ? $this->api->listRoles(null, self::MOST) : null;
        $certifications = $this->access->holds(PermissionKey::CertificationsCertificationView) ? $this->api->listCertifications(limit: self::MOST) : null;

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
