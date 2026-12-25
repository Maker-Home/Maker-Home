<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

use App\Support\Api\Page;
use Tests\Unit\Contract\Samples\RulesHolder;
use Tests\Unit\Contract\Samples\SketchResource;

/**
 * An operation that answers a page of a list, and whose request declares no cursor and no limit.
 *
 * Its description, which every operation carries.
 */
final readonly class PagesWithoutCursor
{
    /**
     * An empty page.
     *
     * @param  RulesHolder  $request  The input, which declares no page fields.
     * @return Page<SketchResource>
     */
    public function __invoke(RulesHolder $request): Page
    {
        return new Page([], null, null, null, null);
    }
}
