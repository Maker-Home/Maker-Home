<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing a session's access record (docs/design.md EVT-37): only the checks that allowed, or
 * only those that refused, if wanted, and the page.
 */
#[Describes('Only the checks that allowed, or only those that refused.', field: 'allowed')]
#[Filter('allowed')]
final class ListSessionAccessRecordsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'allowed' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only checks that allowed, only those that refused, or null for both.
     */
    public function allowed(): ?bool
    {
        $value = $this->validated('allowed');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
