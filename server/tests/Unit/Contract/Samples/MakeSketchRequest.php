<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\MinimumFields;
use Illuminate\Validation\Rule;

/**
 * The body of making a sketch: a rule of every kind the generator translates. The place may be left
 * out, and when it is given it names its room; the body carries at least three of its fields.
 */
#[MinimumFields(3)]
final class MakeSketchRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:1', 'max:100'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'kind' => ['required', Rule::enum(SketchKind::class)],
            'labels' => ['sometimes', 'list', 'max:5'],
            'labels.*' => ['string', 'distinct'],
            'place' => ['sometimes', 'array', 'min:1'],
            'place.room' => ['required_with:place', 'string', 'max:40'],
            'place.row' => ['sometimes', 'integer', 'between:1,99'],
            'dueOn' => ['sometimes', 'date_format:Y-m-d'],
            'link' => ['sometimes', 'url'],
            'contact' => 'sometimes|email',
            'code' => ['sometimes', 'regex:/^[A-Z]{3}$/'],
            'weights' => ['sometimes', 'array'],
            'weights.*' => ['integer'],
            'shared' => ['sometimes', 'boolean'],
            'ratio' => ['sometimes', 'numeric', 'between:0,1'],
            'level' => ['sometimes', 'string', Rule::in(['low', 'high'])],
        ];
    }
}
