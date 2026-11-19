<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Filters;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Filter;

/**
 * The query of a list of sketches that declares two ranges of days, each whole.
 */
#[Filter('priceFrom', reads: 'price')]
#[Filter('priceBefore', reads: 'price')]
#[Filter('pricePreset', reads: 'price')]
#[DayRange(from: 'priceFrom', to: 'priceBefore', preset: 'pricePreset', moments: true)]
#[DayRange(from: 'priceFrom', to: 'priceBefore', preset: 'pricePreset', moments: false)]
final class TwiceRangedSketchesRequest extends ApiRequest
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
            'priceBefore' => ['sometimes', 'string'],
            'pricePreset' => ['sometimes', 'string'],
        ];
    }
}
