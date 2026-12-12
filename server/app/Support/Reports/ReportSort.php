<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;

/**
 * One order a list's report may be run in (docs/design.md REP-3, API-5): a value of its list's own
 * `sort`, a leading minus from last to first. An order on a person's field tells that field of every
 * row by where the row stands, so it says that field's visibility class, and a run in it is refused to a
 * caller who does not see that class for everyone, as the list refuses such an order.
 */
final readonly class ReportSort
{
    /**
     * @param  string  $value  The value, as the list's operation takes it.
     * @param  ?VisibilityClass  $orders  The class of the person's field it orders by; null for an order
     *                                    on nothing of a person.
     */
    public function __construct(
        public string $value,
        public ?VisibilityClass $orders = null,
    ) {}

    /**
     * The permissions a run in it asks for everyone: the one that shows the class of the field it orders
     * by. Empty for an order on nothing of a person.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return $this->orders === null ? [] : [$this->orders->getVisibilityPermission()];
    }
}
