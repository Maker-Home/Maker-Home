<?php

declare(strict_types=1);

namespace App\Http\Requests\Queues;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing a queue's items (docs/design.md QUE-2): only items that are, or are not, taken,
 * if wanted, and the page.
 */
#[Describes('Only items that are, or are not, taken.', field: 'taken')]
#[Filter('taken', reads: 'takenBy')]
final class ListQueueItemsRequest extends ApiRequest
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
            'taken' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only items that are, or are not, taken; null for both.
     */
    public function taken(): ?bool
    {
        $value = $this->validated('taken');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
