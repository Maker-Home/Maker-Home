<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\People;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\Page;
use App\Support\Refusal;
use Tests\Unit\Contract\Samples\ListSketchesRequest;
use Tests\Unit\Contract\Samples\SketchResource;

/**
 * List the sketches. A page of a list, with a query.
 */
final readonly class ListSketches
{
    /**
     * An empty page, or a refusal for the search `refuse`.
     *
     * @param  ListSketchesRequest  $request  The query.
     * @return Page<SketchResource>|Refusal
     */
    public function __invoke(ListSketchesRequest $request): Page|Refusal
    {
        if ($request->validated('search') === 'refuse') {
            return new Refusal(RefusalCode::InvalidArgument, 'No.', 'Refused on purpose.');
        }

        return new Page([], null, null, null, null);
    }
}
