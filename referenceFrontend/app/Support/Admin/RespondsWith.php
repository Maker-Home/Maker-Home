<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Enums\PageReason;

/**
 * Marks a write's controller that answers with a page, or to a script, and not through FormOutcome
 * (docs/codingStandards.md, Pages): `#[RespondsWith(PageReason::ShownOnce)]`. The reason is a case of the
 * fixed list, so a write cannot leave the one path without saying why. The walking test of a write's
 * answer reads it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class RespondsWith
{
    /**
     * @param  PageReason  $reason  Why the write answers with a page or to a script.
     */
    public function __construct(public PageReason $reason) {}
}
