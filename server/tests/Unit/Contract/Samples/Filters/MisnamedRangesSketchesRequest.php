<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Filter;

/**
 * The query of a list of sketches whose bounds of ranges are named wrong and right: a moment's bound that keeps its
 * `At`, one of the moment `at` named `to`, a day's bound named for its field, and three named as the standards have
 * them.
 */
#[Filter('drawnAtFrom', reads: 'drawnAt')]
#[Filter('drawnBefore', reads: 'drawnAt')]
#[Filter('from', reads: 'at')]
#[Filter('to', reads: 'at')]
#[Filter('soldFrom', reads: 'soldOn')]
#[Filter('until', reads: 'soldOn')]
final class MisnamedRangesSketchesRequest extends ApiRequest
{
    /**
     * The filters.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'drawnAtFrom' => ['sometimes', 'string'],
            'drawnBefore' => ['sometimes', 'string'],
            'from' => ['sometimes', 'string'],
            'to' => ['sometimes', 'string'],
            'soldFrom' => ['sometimes', 'string'],
            'until' => ['sometimes', 'string'],
        ];
    }
}
