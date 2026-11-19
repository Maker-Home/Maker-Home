<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Filter;

/**
 * The query of a list of sketches whose range of days is declared wrong: its second bound is a field the
 * request does not take, and its preset reads another field than its bounds.
 */
#[Filter('priceFrom', reads: 'price')]
#[Filter('pricePreset', reads: 'title')]
#[DayRange(from: 'priceFrom', to: 'priceBefore', preset: 'pricePreset', moments: true)]
final class MisrangedSketchesRequest extends ApiRequest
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
            'priceFrom' => ['sometimes', 'string'],
            'pricePreset' => ['sometimes', 'string'],
        ];
    }
}
