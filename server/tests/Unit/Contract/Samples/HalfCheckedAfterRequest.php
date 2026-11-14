<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Validator;

/**
 * A form request that checks two fields beyond its rules, in `after()`, and says so of one of them.
 */
#[Describes('When the sketch is due: a day after it was started.', field: 'dueOn', checkedBeyondRules: true)]
#[Describes('What the sketch is called.', field: 'title')]
final class HalfCheckedAfterRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['startedOn' => ['required', 'date_format:Y-m-d'], 'dueOn' => ['required', 'date_format:Y-m-d'], 'title' => ['required', 'string']];
    }

    /**
     * Refuse a sketch due before it was started, and one called by its start.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'dueOn' => function (Validator $validator): void {
                if ((string) $this->input('dueOn') <= (string) $this->input('startedOn')) {
                    $validator->errors()->add('dueOn', 'A sketch is due after it was started.');
                }
            },
            'title' => function (Validator $validator): void {
                if ($this->input('title') === $this->input('startedOn')) {
                    $validator->errors()->add('title', 'A sketch is not called by the day it was started.');
                }
            },
        ];
    }
}
