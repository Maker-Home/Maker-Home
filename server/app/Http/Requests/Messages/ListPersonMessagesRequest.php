<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the messages to one person (docs/design.md MSG-8, ADM-2): the sources, channels and
 * states and a span of moments, each optional, and the page.
 */
#[Describes('Only messages from these sources, by their values with a comma between, as `instructor,student`.', field: 'source')]
#[Describes('Only messages on these channels, by their values with a comma between.', field: 'channel')]
#[Describes('Only messages that stand one of these ways now, by their values with a comma between, as `bounced,complained,failed`.', field: 'state')]
#[Describes('Only messages recorded at or after this time.', field: 'createdFrom')]
#[Describes('Only messages recorded before this time.', field: 'createdBefore')]
#[Describes(DayRange::DESCRIPTION, field: 'createdPreset', checkedBeyondRules: true)]
#[Filter('source')]
#[Filter('channel')]
#[Filter('state')]
#[Filter('createdFrom', reads: 'createdAt')]
#[Filter('createdBefore', reads: 'createdAt')]
#[Filter('createdPreset', reads: 'createdAt')]
#[DayRange(from: 'createdFrom', to: 'createdBefore', preset: 'createdPreset', moments: true)]
final class ListPersonMessagesRequest extends ApiRequest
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
        return [...$this->messageRules(), ...$this->pageRules()];
    }
}
