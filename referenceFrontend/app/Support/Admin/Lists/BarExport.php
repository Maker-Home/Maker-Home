<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * Export in a list's bar (docs/design.md ADM-1, REP-7): the list's report, its filters as the report takes
 * them, its order, and the list's own path, which a refusal leads back to.
 */
final readonly class BarExport
{
    /**
     * @param  string  $report  The report's key.
     * @param  array<string, string>  $parameters  The list's filters as the report's parameters, by name.
     * @param  ?string  $sort  The list's order; null for its own.
     * @param  string  $list  The list's path alone.
     */
    public function __construct(
        public string $report,
        public array $parameters,
        public ?string $sort,
        public string $list,
    ) {}
}
