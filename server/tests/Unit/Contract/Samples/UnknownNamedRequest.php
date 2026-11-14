<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\NamedInput;

/**
 * A form request that names an input its rules do not declare.
 */
#[NamedInput('nowhere', 'sketchNowhereInput')]
final class UnknownNamedRequest extends ApiRequest
{
    /**
     * A title alone.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return ['title' => ['sometimes', 'string', 'max:100']];
    }
}
