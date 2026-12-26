<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Support\Api\Page;

/**
 * An operation that answers a page of a list, takes none of the page's fields and is not named for a list, for
 * the route walk's own test.
 *
 * It exists only for the tests.
 */
final readonly class ReadSamplePage
{
    /**
     * A page of the samples: none.
     *
     * @return Page<SampleResource>
     */
    public function __invoke(): Page
    {
        return new Page([], null, null, null, null);
    }
}
