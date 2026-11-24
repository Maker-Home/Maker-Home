<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

/**
 * The tiles of the numbers to watch on the admin's home (docs/design.md QUE-1, REP-1, D262), fed
 * by service providers as the menu is: each area's service provider adds the tiles of its own metrics,
 * and nobody edits the page. One instance lives for the application. The home asks listMetrics once, for the keys
 * of {@see for()}, the tiles whose permissions the person holds. Two tiles may not show one metric.
 */
final class HomeNumbers
{
    /** @var array<string, HomeNumber> The tiles, by the metric each shows. */
    private array $numbers = [];

    /**
     * Add a tile.
     *
     * @param  HomeNumber  $number  The tile.
     *
     * @throws \LogicException When another tile already shows its metric.
     */
    public function add(HomeNumber $number): void
    {
        if (isset($this->numbers[$number->metricKey])) {
            throw new \LogicException("Two tiles of the admin's home show the metric {$number->metricKey}.");
        }
        $this->numbers[$number->metricKey] = $number;
    }

    /**
     * The tiles whose operations a person may call, in their order.
     *
     * @param  \Closure(string): bool  $holds  Whether the person may call an operation, by its id.
     * @return list<HomeNumber>
     */
    public function for(\Closure $holds): array
    {
        $shown = array_values(array_filter($this->numbers, static fn (HomeNumber $number): bool => array_all($number->operations, $holds)));
        usort($shown, static fn (HomeNumber $first, HomeNumber $second): int => [$first->position, $first->metricKey] <=> [$second->position, $second->metricKey]);

        return $shown;
    }
}
