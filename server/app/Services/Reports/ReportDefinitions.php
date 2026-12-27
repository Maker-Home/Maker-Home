<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Reports\SortedReport;
use App\Enums\Reports\ReportPeriodType;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportParameter;
use Closure;

/**
 * The catalogue of reports (REP-3, REP-4): each part adds its definitions from its own service provider, as a
 * closure that makes the definition when the catalogue is first read, so that adding one builds nothing at
 * boot.
 *
 * It holds only what was added. A definition is checked as it is first read: a key no other report has,
 * columns and parameters each with a key of their own, at most {@see ReportDefinition::MOST_PARTS} columns, numbers,
 * parameters and orders, each counted apart, a report with a column of a person's field, a
 * parameter that filters on one or a past day that tells one marked as holding personal data, and periods
 * compared only by a report of a period. That its rows name nobody is held when it is run. One that fails is
 * a mistake in its part's code, and reading the catalogue throws.
 */
final class ReportDefinitions
{
    /** @var list<Closure(): ReportDefinition> The definitions added, each made when the catalogue is first read. */
    private array $added = [];

    /** @var ?array<string, ReportDefinition> The definitions by key, once made. */
    private ?array $made = null;

    /**
     * Add a definition.
     *
     * @param  Closure(): ReportDefinition  $definition  Makes it.
     */
    public function add(Closure $definition): void
    {
        $this->added[] = $definition;
        $this->made = null;
    }

    /**
     * Every definition, by key, in the order of their keys.
     *
     * @return array<string, ReportDefinition>
     *
     * @throws \LogicException For a definition that fails its checks.
     */
    public function all(): array
    {
        if ($this->made !== null) {
            return $this->made;
        }
        $made = [];
        foreach ($this->added as $make) {
            $definition = $make();
            $key = $definition->key();
            if (isset($made[$key])) {
                throw new \LogicException("Two reports have the key {$key}.");
            }
            self::check($definition);
            $made[$key] = $definition;
        }
        ksort($made);

        return $this->made = $made;
    }

    /** The definition a key names; null for none. */
    public function find(string $key): ?ReportDefinition
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * Check one definition.
     *
     * @throws \LogicException Where it fails.
     */
    private static function check(ReportDefinition $definition): void
    {
        $key = $definition->key();
        if (preg_match('/^[a-z][A-Za-z0-9]{0,39}$/', $key) !== 1) {
            throw new \LogicException("A report's key is lowerCamelCase: {$key}.");
        }
        $columns = array_map(static fn (ReportColumn $column): string => $column->key, $definition->columns());
        $parameters = array_map(static fn (ReportParameter $parameter): string => $parameter->name, $definition->parameters());
        if ($columns === [] || count(array_unique($columns)) !== count($columns) || count(array_unique($parameters)) !== count($parameters)) {
            throw new \LogicException("The report {$key} has no column, or two columns or parameters of one name.");
        }
        foreach ($definition->columns() as $column) {
            if ($column->visibility !== null && ! $definition->holdsPersonalData()) {
                throw new \LogicException("The report {$key} shows a person's field in {$column->key} and says it holds no personal data.");
            }
        }
        foreach ($definition->parameters() as $parameter) {
            if ($parameter->filters !== null && ! $definition->holdsPersonalData()) {
                throw new \LogicException("The report {$key} filters on a person's field by {$parameter->name} and says it holds no personal data.");
            }
        }
        if ($definition->pastDayClass() !== null && ! $definition->holdsPersonalData()) {
            throw new \LogicException("The report {$key} tells a person's field for a past day and says it holds no personal data.");
        }
        if ($definition->comparesPeriods() && $definition->period() !== ReportPeriodType::Period) {
            throw new \LogicException("The report {$key} compares periods and is run for one day.");
        }
        if ($definition->numbers() === []) {
            throw new \LogicException("The report {$key} defines nothing it shows (REP-1).");
        }
        $sorts = $definition instanceof SortedReport ? $definition->sorts() : [];
        if (max(count($definition->columns()), count($definition->numbers()), count($definition->parameters()), count($sorts)) > ReportDefinition::MOST_PARTS) {
            throw new \LogicException("The report {$key} has more than ".ReportDefinition::MOST_PARTS.' columns, numbers, parameters or orders.');
        }
    }
}
