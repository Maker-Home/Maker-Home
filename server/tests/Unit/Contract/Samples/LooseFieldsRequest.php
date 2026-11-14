<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use Illuminate\Foundation\Http\Attributes\FailOnUnknownFields;

/**
 * A form request that asks Laravel to take fields its rules do not declare, which the API layer refuses
 * all the same.
 */
#[FailOnUnknownFields(false)]
final class LooseFieldsRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['title' => ['required', 'string', 'max:100']];
    }
}
