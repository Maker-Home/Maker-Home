<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the mailing lists (docs/design.md MSG-3, API-25): only the lists that take a sign-up from
 * the public, or only those that do not; a page at a time.
 */
#[Describes('`true` for only the lists that take a sign-up from the public, `false` for only those that do not, which only a caller who reads every list is given. Left out for every list the caller may read.', field: 'takesSignUps')]
#[Filter('takesSignUps')]
final class ListMailingListsRequest extends ApiRequest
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
            'takesSignUps' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the lists that take a sign-up, or only those that do not; null for both.
     */
    public function takesSignUps(): ?bool
    {
        $value = $this->validated('takesSignUps');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
