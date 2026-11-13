<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples\Bad;

use App\Http\Requests\ApiRequest;

/**
 * Input with a rule the generator has no translation of, and a field no rule gives a type.
 */
final class UuidRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reference' => ['required', 'uuid'], 'anything' => ['required']];
    }
}
