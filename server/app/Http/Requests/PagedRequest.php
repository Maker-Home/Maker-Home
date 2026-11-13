<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Api\PageRequest;

/**
 * The paging fields of a list's form request (docs/design.md API-5, SEC-48): `cursor`, the `nextCursor`
 * of the page before, and `limit`, from 1 to 200, 50 when not given. A list's request adds
 * {@see pageRules()} to its own rules and reads the page with {@see page()}.
 */
trait PagedRequest
{
    /**
     * The rules of the two paging fields.
     *
     * @return array<string, list<string>>
     */
    protected function pageRules(): array
    {
        return [
            'cursor' => ['sometimes', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.PageRequest::MAXIMUM_LIMIT],
        ];
    }

    /**
     * The page asked for.
     */
    public function page(): PageRequest
    {
        $cursor = $this->validated('cursor');
        $limit = $this->validated('limit');

        return new PageRequest(
            is_string($cursor) ? $cursor : null,
            is_numeric($limit) ? (int) $limit : PageRequest::DEFAULT_LIMIT,
        );
    }
}
