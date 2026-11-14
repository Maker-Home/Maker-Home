<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Validator;

/**
 * A form request that checks a field beyond its rules, in `after()`, and says nothing of it.
 */
final class UncheckedAfterRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['startedOn' => ['required', 'date_format:Y-m-d'], 'dueOn' => ['required', 'date_format:Y-m-d']];
    }

    /**
     * Refuse a sketch due before it was started.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['dueOn' => function (Validator $validator): void {
            if ((string) $this->input('dueOn') <= (string) $this->input('startedOn')) {
                $validator->errors()->add('dueOn', 'A sketch is due after it was started.');
            }
        }];
    }
}
