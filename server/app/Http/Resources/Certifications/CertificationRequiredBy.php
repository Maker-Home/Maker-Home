<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\References;

/**
 * What requires a certification (docs/design.md CERT-2, CERT-5): the tools, the areas and the programs that
 * are not retired and list it among what they require, each in name order. A tool, an area or a program the
 * caller may not see is left out, as any record they may not see is.
 */
final readonly class CertificationRequiredBy
{
    /**
     * @param  list<Reference>  $tools  The tools that require it, by name; empty for none.
     * @param  list<Reference>  $areas  The areas that require it, by name; empty for none.
     * @param  list<Reference>  $programs  The programs that require it before registering for a session of them (CERT-5), by name; empty for none. Every one to a caller who holds the permission to read or to manage every program, and to anyone else those of an audience they can come to, as the list of programs gives them.
     */
    public function __construct(
        /** @var list<Reference> The tools that require it, by name; empty for none. */
        #[References('tool')] public array $tools,
        /** @var list<Reference> The areas that require it, by name; empty for none. */
        #[References('area')] public array $areas,
        /** @var list<Reference> The programs that require it before registering for a session of them (CERT-5), by name; empty for none. Every one to a caller who holds the permission to read or to manage every program, and to anyone else those of an audience they can come to, as the list of programs gives them. */
        #[Derived] #[References('program')] public array $programs,
    ) {}
}
