<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Tools\ToolSummary;

/**
 * What requires a certification (docs/design.md CERT-2): the tools and the areas that are not retired and
 * list it among what they require, each in name order. A tool or an area the caller may not see is left
 * out, as any record they may not see is.
 */
final readonly class CertificationRequiredBy
{
    /**
     * @param  list<ToolSummary>  $tools  The tools that require it, by name; empty for none.
     * @param  list<AreaSummary>  $areas  The areas that require it, by name; empty for none.
     */
    public function __construct(
        /** @var list<ToolSummary> The tools that require it, by name; empty for none. */
        public array $tools,
        /** @var list<AreaSummary> The areas that require it, by name; empty for none. */
        public array $areas,
    ) {}
}
