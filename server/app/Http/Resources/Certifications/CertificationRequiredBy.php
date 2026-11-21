<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\Courses\CourseSummary;
use App\Http\Resources\Tools\ToolSummary;
use App\Support\Contract\Derived;

/**
 * What requires a certification (docs/design.md CERT-2, CERT-5): the tools, the areas and the courses that
 * are not retired and list it among what they require, each in name order. A tool, an area or a course the
 * caller may not see is left out, as any record they may not see is.
 */
final readonly class CertificationRequiredBy
{
    /**
     * @param  list<ToolSummary>  $tools  The tools that require it, by name; empty for none.
     * @param  list<AreaSummary>  $areas  The areas that require it, by name; empty for none.
     * @param  list<CourseSummary>  $courses  The courses that require it before registering for a class of them (CERT-5), by name; empty for none. Every one to a caller who holds the permission to read or to manage every course, and to anyone else those of an audience they can come to, as the list of courses gives them.
     */
    public function __construct(
        /** @var list<ToolSummary> The tools that require it, by name; empty for none. */
        public array $tools,
        /** @var list<AreaSummary> The areas that require it, by name; empty for none. */
        public array $areas,
        /** @var list<CourseSummary> The courses that require it before registering for a class of them (CERT-5), by name; empty for none. Every one to a caller who holds the permission to read or to manage every course, and to anyone else those of an audience they can come to, as the list of courses gives them. */
        #[Derived] public array $courses,
    ) {}
}
