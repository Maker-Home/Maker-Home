<?php

declare(strict_types=1);

namespace App\Http\Requests\TimeEntries;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;

/**
 * The input of listing a session's time entries (docs/design.md INS-2): the page.
 */
final class ListSessionTimeEntriesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->pageRules(),
        ];
    }
}
