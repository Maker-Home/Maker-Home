<?php

declare(strict_types=1);

namespace App\Http\Requests\Channels;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the automatic channels (docs/design.md SLK-4): only those that follow one set, or
 * whose set names one plan or role, each if wanted, and the page.
 */
#[Describes('Only the channels that follow this set of people.', field: 'set')]
#[Describes('Only the channels whose set names this plan or role, by its id: a course\'s page lists the channels of its set this way.', field: 'recordId')]
#[Filter('set', reads: 'peopleSet')]
#[Filter('recordId', reads: 'peopleSet')]
final class ListAutomaticChannelsRequest extends ApiRequest
{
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
            'set' => ['sometimes', Rule::enum(PeopleSetKey::class)],
            'recordId' => ['sometimes', 'string', ChannelFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The set asked for; null for any.
     */
    public function set(): ?PeopleSetKey
    {
        $set = $this->validated('set');

        return is_string($set) ? PeopleSetKey::from($set) : null;
    }

    /**
     * The plan or role asked for; null for any.
     */
    public function recordId(): ?string
    {
        $id = $this->validated('recordId');

        return is_string($id) ? $id : null;
    }
}
