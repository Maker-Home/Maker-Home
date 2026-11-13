<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * The form request of a list that takes nothing but its page.
 */
final class PagedListRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The paging fields alone.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->pageRules();
    }
}
