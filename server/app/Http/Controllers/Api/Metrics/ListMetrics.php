<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Metrics;

use App\Contracts\Metrics\MetricSource;
use App\Contracts\PermissionAnswer;
use App\Http\Requests\Metrics\ListMetricsRequest;
use App\Http\Resources\Metrics\Metric;
use App\Http\Resources\Metrics\MetricList;
use App\Services\Metrics\MetricSources;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;
use Psr\Clock\ClockInterface;

/**
 * List the metrics the caller may be given, each worked out now (docs/design.md REP-1, REP-6, P6, P12):
 * the numbers an admin's home shows under the numbers to watch, and that a board's post, a screen on a
 * wall or a spreadsheet with a key reads the same way, naming the keys it draws. A metric is one named
 * number with one written definition, never stored. It is given only to a caller who holds the
 * permission of what it counts for every record, by a live role or a key's grant: a metric the caller may
 * not be given is left out, never refused. The list is by key, a page at a time, and only the sources of
 * the metrics on the page are read, so a call costs at most the statements those sources state.
 */
final readonly class ListMetrics
{
    /**
     * @param  MetricSources  $sources  The catalogue of metrics.
     * @param  PermissionAnswer  $permissions  Whether the caller holds each metric's own permission.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     * @param  ClockInterface  $clock  The moment the numbers are of.
     */
    public function __construct(
        private MetricSources $sources,
        private PermissionAnswer $permissions,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * One page of the metrics.
     *
     * @param  ListMetricsRequest  $request  The keys and the page.
     * @return MetricList|Refusal A refusal with code `malformed` for a key named twice, or a cursor this
     *                            list did not give.
     *
     * @throws \LogicException When a source gives no value for a metric of the page, which it declares it counts.
     */
    public function __invoke(ListMetricsRequest $request): MetricList|Refusal
    {
        $keys = $request->metricKeys();
        if ($keys !== null && count($keys) !== count(array_unique($keys))) {
            return StandardRefusals::malformed(['key' => 'Name each key once.']);
        }
        $page = $request->page();
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->toArray()['metricKey'] ?? null;
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $caller = Caller::of($request);
        $held = [];
        $given = [];
        foreach ($this->sources->all() as $key => $entry) {
            if ($keys !== null && ! in_array($key, $keys, true)) {
                continue;
            }
            $permission = $entry['definition']->permission;
            // A personal token its person narrowed reads only the metrics of the areas it was given (API-18).
            $held[$permission->value] ??= TokenChoice::givesAreaOf($caller, $permission) && $this->permissions->holdsForEveryRecord($caller, $permission) === true;
            if ($held[$permission->value]) {
                $given[$key] = $entry;
            }
        }
        $whole = count($given);
        $given = array_filter($given, static fn (string|int $key): bool => $after === null || strcmp((string) $key, $after) > 0, ARRAY_FILTER_USE_KEY);
        $shown = array_slice($given, 0, $page->limit, true);
        $values = $this->read($shown);
        $items = [];
        foreach ($shown as $key => $entry) {
            $items[] = Metric::of($entry['definition'], $values[$key] ?? throw new \LogicException("The source of the metric {$key} gave no value for it."));
        }
        $last = array_key_last($shown);
        $next = count($given) > $page->limit && $last !== null ? $this->pager->seal(new Cursor(['metricKey' => (string) $last])) : null;

        $counted = Page::counted($items, $next, $page, $whole);

        return new MetricList($items, $next, $counted->totalSize, $counted->totalSizeIsMore);
    }

    /**
     * Work out the metrics of a page, asking each source once for its own.
     *
     * @param  array<string, array{definition: MetricDefinition, source: MetricSource}>  $shown  The metrics of the page, by key.
     * @return array<string, MetricValue> By key.
     */
    private function read(array $shown): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $bySource = [];
        foreach ($shown as $key => $entry) {
            $id = spl_object_id($entry['source']);
            $bySource[$id]['source'] = $entry['source'];
            $bySource[$id]['keys'][] = (string) $key;
        }
        $values = [];
        foreach ($bySource as $asked) {
            foreach ($asked['source']->read($asked['keys'], $now) as $value) {
                $values[$value->key] = $value;
            }
        }

        return $values;
    }
}
