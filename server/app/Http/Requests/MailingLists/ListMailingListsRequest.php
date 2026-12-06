<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of listing the mailing lists (docs/design.md MSG-3, API-25): only the lists that take a sign-up from
 * the public, or only those that do not, as {@see MailingListListFields} reads it; a page at a time.
 */
#[Describes('`true` for only the lists that take a sign-up from the public, `false` for only those that do not, which only a caller who reads every list is given. Left out for every list the caller may read.', field: 'takesSignUps')]
#[Filter('takesSignUps')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ListMailingListsRequest extends ApiRequest
{
    use MailingListListFields;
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
            ...$this->listRules(),
            ...$this->pageRules(),
        ];
    }
}
