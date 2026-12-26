<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Settings\AnyObject;
use Illuminate\Validation\Rule;

/**
 * The body of making a sketch: a rule of every type the generator translates. The place may be left
 * out, and when it is given it names its room, and it is a named input; the body carries at least three
 * of its fields.
 */
#[MinimumFields(3)]
#[Describes('A new sketch.')]
#[Describes('What the sketch is called.', field: 'title')]
#[NamedInput('place', 'sketchPlaceInput')]
#[InputDefault('shared', false)]
#[Describes('The room it is drawn in.', field: 'place.room')]
#[Describes('How hard it is to draw: `low` or `high`.', field: 'level')]
#[Describes('What its drawer notes.', field: 'note')]
#[Describes('Its labels.', field: 'labels')]
#[Describes('Where it is drawn.', field: 'place')]
#[Describes('The row it is drawn in.', field: 'place.row')]
#[Describes('The day it is due.', field: 'dueOn')]
#[Describes('Where it is shown.', field: 'link')]
#[Describes('Where its drawer is written to.', field: 'contact')]
#[Describes('Its code of three capitals.', field: 'code')]
#[Describes('How much each part counts.', field: 'weights')]
#[Describes('Whether others see it.', field: 'shared')]
#[Describes('Its width over its height.', field: 'ratio')]
#[Describes('What its drawer adds, as they write it.', field: 'extras')]
#[Example(['title' => 'A sketch', 'type' => 'draft', 'shared' => true])]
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
            'type' => ['required', Rule::enum(SketchType::class)],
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
            'extras' => ['sometimes', new AnyObject],
        ];
    }
}
