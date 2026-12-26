<?php

declare(strict_types=1);

namespace Tests\Support\Api\People;

use App\Support\Api\Page;

/**
 * List the samples.
 *
 * It exists only for the tests.
 */
final readonly class ListSamples
{
    /**
     * A page of the samples: none.
     *
     * @param  ListSamplesRequest  $request  The filters and the page.
     * @return Page<SampleResource>
     */
    public function __invoke(ListSamplesRequest $request): Page
    {
        return new Page([], null, null, null, null);
    }
}
