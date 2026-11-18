<?php

declare(strict_types=1);

namespace App\Http\Requests\RateLimits;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing what is being limited: one class's hits only, if wanted, and the page.
 */
#[Describes('Only hits of this rate limit class.', field: 'rateLimitClass')]
#[Filter('rateLimitClass')]
final class ListRateLimitHitsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The class, and the paging fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'rateLimitClass' => ['sometimes', 'string', 'max:40'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The class asked for, as sent; null for every class.
     */
    public function rateLimitClass(): ?string
    {
        $class = $this->validated('rateLimitClass');

        return is_string($class) ? $class : null;
    }
}
