<?php

declare(strict_types=1);

namespace App\Support\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Contract\DayRange;
use App\Support\Lists\DatePreset;

/**
 * A parameter of a report beyond its day or period (REP-3): what a run may narrow it to,
 * such as one standing. A value is text; where the report lists its choices, a value is one of them.
 *
 * A parameter that keeps the rows to those whose field has a value tells that field of every row it
 * keeps, so it says the visibility class of that field, and a run given it is refused to a caller who
 * does not see that class for everyone (SEC-10, API-5, REP-7), as a list refuses such a filter. One
 * that filters on what no visibility class shows, as a saved payment method, names the permission it asks
 * for everyone instead, as its list does, and one that reads more than its class, as words found in an
 * email address or a person named by their id, names the permission that shows the rest beside it.
 *
 * A list's preset of days is a parameter that names its list's range and lists no choices, its values
 * being the presets of {@see DatePreset} ({@see datePreset()}): a view or a schedule keeps the preset as asked, and a run is given the bounds it
 * resolves to on the run's day, so a kept run holds the days it covered.
 */
final readonly class ReportParameter
{
    /**
     * @param  string  $name  lowerCamelCase, unique within the report.
     * @param  string  $description  What it narrows, for a person.
     * @param  list<string>  $choices  The values it takes; empty for any text of up to 200 characters.
     * @param  bool  $required  Whether a run must give it.
     * @param  ?VisibilityClass  $filters  The class of the person's field it keeps the rows to; null for a
     *                                     parameter that filters on nothing of a person.
     * @param  ?Permission  $asks  The permission it asks for everyone, where it filters on what no
     *                             visibility class shows or on more than its class; null for none.
     * @param  ?DayRange  $range  The list's range of days, where it is that range's preset; null otherwise.
     *
     * @throws \InvalidArgumentException For a name that is not lowerCamelCase.
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $choices = [],
        public bool $required = false,
        public ?VisibilityClass $filters = null,
        public ?Permission $asks = null,
        public ?DayRange $range = null,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $name) !== 1) {
            throw new \InvalidArgumentException("A report parameter's name is lowerCamelCase: {$name}.");
        }
    }

    /**
     * The preset of a list's range of days, named as the list names it, with no choices (the checks of a
     * run's parameters take a value the presets take), and filtering on what its bounds filter on.
     *
     * @param  class-string  $list  The list operation's form request, which declares the range.
     * @param  ?VisibilityClass  $filters  The class its bounds filter on; null for none.
     * @param  ?Permission  $asks  The permission its bounds ask; null for none.
     *
     * @throws \LogicException When the request declares no range of days.
     */
    public static function datePreset(string $list, ?VisibilityClass $filters = null, ?Permission $asks = null): self
    {
        $range = DayRange::of($list) ?? throw new \LogicException("{$list} declares no range of days.");

        return new self($range->preset, DayRange::DESCRIPTION, filters: $filters, asks: $asks, range: $range);
    }

    /**
     * The permissions a run given it asks for everyone, each of them needed: the one that shows the
     * class it filters on, then the one it asks itself. Empty for one that filters on nothing of a person.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $permissions = [];
        foreach ([$this->filters?->getVisibilityPermission(), $this->asks] as $permission) {
            if ($permission !== null) {
                $permissions[$permission->value] = $permission;
            }
        }

        return array_values($permissions);
    }
}
