<?php

declare(strict_types=1);

namespace App\Http\Requests\Metrics;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the metrics (docs/design.md REP-1): only the metrics of some keys, if wanted, and
 * the page.
 */
#[Describes('Only the metrics of these keys, with a comma between, as `membersInGoodStanding,membersInGrace`, each once: a key named twice is refused. A key that names no metric, or one the caller may not be given, matches nothing. Left out for every metric the caller may be given.', field: 'key')]
#[Filter('key')]
final class ListMetricsRequest extends ApiRequest
{
    use PagedRequest;

    /** What one key looks like. */
    private const string KEY = '[a-z][A-Za-z0-9]{0,63}';

    /**
     * The keys, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'key' => ['sometimes', 'string', 'max:1024', 'regex:/^'.self::KEY.'(?:,'.self::KEY.')*$/'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The keys asked for, in the order sent, a repeat kept so that it can be refused; null for every metric.
     *
     * @return ?list<string>
     */
    public function metricKeys(): ?array
    {
        $keys = $this->validated('key');

        return is_string($keys) ? explode(',', $keys) : null;
    }
}
