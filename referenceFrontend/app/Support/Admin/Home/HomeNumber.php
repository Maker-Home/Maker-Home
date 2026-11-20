<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use App\ApiClient\Metric;
use App\ApiClient\PermissionKey;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * One tile of the numbers to watch on the admin's home (docs/design.md QUE-1, REP-1, D262): the metric it
 * shows, the metric its second line is drawn from, the permissions both need, and the list it leads to.
 * The tile is labeled with the metric's own name, as listMetrics answers it, and drawn only where the
 * API gave that metric. A tile whose second line is drawn from its own metric, such as one that says its
 * period or the part and the whole it counts, names its own key as its second key; the home asks each
 * key once. The query of the list it leads to is made from its own metric, so that a tile of a period
 * leads to the list of that period.
 *
 *     new HomeNumber('membersInGoodStanding', 10, [PermissionKey::MembersMembershipList], 'membersInGrace', $words, 'admin.people.index', static fn (Metric $metric): array => ['standing' => 'good'])
 */
final readonly class HomeNumber
{
    /**
     * @param  string  $metricKey  The metric it shows.
     * @param  int  $position  Where it stands: lower first.
     * @param  list<PermissionKey>  $permissions  What the person must hold for the metrics to be asked: each.
     * @param  ?string  $secondKey  The metric its second line is drawn from; null for none.
     * @param  ?\Closure(Metric): string  $secondLine  The second line's words, from that metric; null for none.
     * @param  ?string  $routeName  The named route the tile leads to; null where it leads nowhere.
     * @param  ?\Closure(Metric): array<string, string>  $routeQuery  The route's query, from the tile's own metric; null for none.
     */
    public function __construct(
        public string $metricKey,
        public int $position,
        public array $permissions,
        public ?string $secondKey = null,
        public ?\Closure $secondLine = null,
        public ?string $routeName = null,
        public ?\Closure $routeQuery = null,
    ) {}

    /**
     * The keys of the metrics it asks for: its own and its second's.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return $this->secondKey === null ? [$this->metricKey] : [$this->metricKey, $this->secondKey];
    }

    /**
     * Where it leads; null where it leads nowhere.
     *
     * @param  UrlGenerator  $urls  Makes the address.
     * @param  Metric  $metric  The tile's own metric, as listMetrics answers it.
     */
    public function href(UrlGenerator $urls, Metric $metric): ?string
    {
        if ($this->routeName === null) {
            return null;
        }

        return $urls->route($this->routeName, $this->routeQuery === null ? [] : ($this->routeQuery)($metric));
    }
}
