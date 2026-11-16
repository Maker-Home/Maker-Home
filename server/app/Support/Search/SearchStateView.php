<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * How search stands now (docs/design.md ADM-13, R602): whether it is set up, whether the engine answers,
 * whether a run is bringing the copy in step, and each group's counts.
 */
final readonly class SearchStateView
{
    /**
     * @param  bool  $setUp  Whether the server's environment gives the engine's host and key.
     * @param  bool  $working  Whether the engine answers and takes the key now.
     * @param  bool  $rebuilding  Whether a run holds the claim on the copy now: a rebuild, or a catch-up.
     * @param  list<SearchGroupCount>  $groups  Each group a source declares, in the fixed order of the groups.
     */
    public function __construct(
        public bool $setUp,
        public bool $working,
        public bool $rebuilding,
        public array $groups,
    ) {}
}
