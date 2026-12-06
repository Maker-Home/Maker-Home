<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\RetiredFilter;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;

/**
 * The input of a mailing list's place in the list of mailing lists (docs/design.md ADM-1, MSG-3): the list's own
 * filter, optional, as {@see MailingListListFields} reads it for the list, and no page.
 */
#[Describes('`true` for only the lists that take a sign-up from the public, `false` for only those that do not, which only a caller who reads every list is given. Left out for every list the caller may read.', field: 'takesSignUps')]
#[Filter('takesSignUps')]
#[Describes(RetiredFilter::WORDS, field: RetiredFilter::FIELD)]
#[InputDefault(RetiredFilter::FIELD, false)]
#[Filter(RetiredFilter::FIELD, reads: 'retiredAt')]
final class ReadMailingListNeighborsRequest extends ApiRequest
{
    use MailingListListFields;

    /**
     * The list's filter.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->listRules();
    }
}
