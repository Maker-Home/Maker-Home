<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

/**
 * One day of the admin home's What's new band (docs/design.md QUE-1): the day the changes landed, and
 * the changes, New first, then Fixed, then the rest, each group newest first.
 */
final readonly class ChangelogDay
{
    /**
     * @param  string  $day  The day the changes landed, as git's committer date in UTC: `2026-11-04`.
     * @param  list<ChangelogEntry>  $entries  Its changes, in the order the band draws them.
     */
    public function __construct(
        public string $day,
        public array $entries,
    ) {}
}
