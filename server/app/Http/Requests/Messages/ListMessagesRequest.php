<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing every message to a person (docs/design.md MSG-8, ADM-1): the sources, channels and
 * states, a span of moments, one person and words in the recipient's name, each optional, and the page.
 */
#[Describes('Only messages from these sources, by their values with a comma between, as `instructor,student`.', field: 'source')]
#[Describes('Only messages on these channels, by their values with a comma between.', field: 'channel')]
#[Describes('Only messages that stand one of these ways now, by their values with a comma between, as `bounced,complained,failed`.', field: 'state')]
#[Describes('Only messages recorded at or after this time.', field: 'createdFrom')]
#[Describes('Only messages recorded before this time.', field: 'createdBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'createdPreset', checkedBeyondRules: true)]
#[Describes('Only messages to this person.', field: 'personId')]
#[Describes('Words each found in the display name of the person a message went to.', field: 'search')]
#[Filter('source')]
#[Filter('channel')]
#[Filter('state')]
#[Filter('createdFrom', reads: 'createdAt')]
#[Filter('createdBefore', reads: 'createdAt')]
#[Filter('createdPreset', reads: 'createdAt')]
#[Filter('personId', reads: 'person')]
#[Filter('search', reads: 'person')]
#[DayRange(from: 'createdFrom', to: 'createdBefore', preset: 'createdPreset', moments: true)]
final class ListMessagesRequest extends ApiRequest
{
    use MessageListFields;
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->messageRules(),
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The person asked for, by public id; null for everyone.
     */
    public function personId(): ?string
    {
        $id = $this->validated('personId');

        return is_string($id) ? $id : null;
    }

    /**
     * The words of the search, split on white space; none where none was sent.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return $words === false ? [] : $words;
    }
}
