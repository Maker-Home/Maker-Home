<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Filter;

/**
 * The query of a list of the people who drew sketches: a filter on a field of a person's record.
 */
#[Filter('email')]
final class SketchOwnersRequest extends ApiRequest
{
    /**
     * The filter.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['email' => ['sometimes', 'string']];
    }
}
