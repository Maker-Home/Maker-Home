<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Api\PageRequest;
use App\Support\Contract\LargestLimit;
use App\Support\Contract\QueryBoolean;

/**
 * The paging fields of a list's form request (API-5, SEC-48): `cursor`, the `nextCursor`
 * of the page before, `limit`, from 1 to 200, 50 when not given, and `returnTotalSize`, true for the
 * list's total beside the page. A list whose rows a catalogue caps declares that cap as its largest page,
 * above 200 where the catalogue holds more, so one page holds it all; a page not sized is then 50 or the
 * cap, whichever is less. A larger limit is brought down to the largest, never refused (AIP-158).
 */
trait PagedRequest
{
    /**
     * The rules of the three paging fields.
     *
     * @return array<string, list<mixed>>
     */
    protected function pageRules(): array
    {
        return [
            'cursor' => ['sometimes', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1', new LargestLimit($this->largestLimit())],
            'returnTotalSize' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The most items one page may have: 200, or the cap of the catalogue that caps the list's rows.
     *
     * @return positive-int
     */
    protected function largestLimit(): int
    {
        return PageRequest::MAXIMUM_LIMIT;
    }

    /**
     * The page asked for: a limit over the largest is brought down to the largest (AIP-158).
     */
    public function page(): PageRequest
    {
        $cursor = $this->validated('cursor');
        $limit = $this->validated('limit');
        $total = $this->validated('returnTotalSize');

        return new PageRequest(
            is_string($cursor) ? $cursor : null,
            is_numeric($limit) ? min((int) $limit, $this->largestLimit()) : PageRequest::defaultLimit($this->largestLimit()),
            $total === true || $total === 'true',
            $this->largestLimit(),
        );
    }
}
