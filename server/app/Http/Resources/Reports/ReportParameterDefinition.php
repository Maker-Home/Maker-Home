<?php

declare(strict_types=1);

namespace App\Http\Resources\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Contract\Example;

/**
 * A parameter of a report beyond its day or period (REP-3).
 */
#[Example(['name' => 'plan', 'description' => 'Keeps the rows to one plan.', 'choices' => [], 'required' => false, 'filters' => null, 'requiredPermissions' => []])]
final readonly class ReportParameterDefinition
{
    /**
     * @param  string  $name  Its name, as a run's `parameters` key.
     * @param  string  $description  What it narrows.
     * @param  list<string>  $choices  The values it takes; empty for any text.
     * @param  bool  $required  Whether a run must give it.
     * @param  ?VisibilityClass  $filters  The class of the person's field it keeps the rows to: a run
     *                                     given it is refused to a caller who does not see that class
     *                                     for everyone. Null for one that filters on nothing of a person.
     * @param  list<Permission>  $requiredPermissions  The permissions a run given it asks, every one of
     *                                                 them needed for everyone, unlike a list's
     *                                                 `x-shownWith`, where any one is enough: the one that
     *                                                 shows the class it filters on, and any it asks beside.
     *                                                 A client leaves out of its form a parameter whose
     *                                                 permissions the caller does not all hold. Empty for
     *                                                 one that asks none.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $choices,
        public bool $required,
        public ?VisibilityClass $filters,
        public array $requiredPermissions,
    ) {}
}
