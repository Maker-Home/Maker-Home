<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * A body with no example, whose one field says what it holds.
 */
#[Describes('What it is called.', field: 'title')]
final class UnsampledRequest extends ApiRequest
{
    /**
     * The one field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['title' => ['required', 'string', 'max:100']];
    }
}
