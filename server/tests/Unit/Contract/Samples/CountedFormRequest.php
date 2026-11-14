<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Api\FormBodyRequest;
use App\Support\Contract\InQuery;

/**
 * A form that breaks the rules of a form: a field that is a number, which no form carries, and a field
 * of the query its rules do not declare.
 */
#[InQuery('code')]
final class CountedFormRequest extends FormBodyRequest
{
    /**
     * A count.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['count' => ['required', 'integer']];
    }
}
