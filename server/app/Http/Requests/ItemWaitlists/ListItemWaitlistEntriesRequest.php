<?php

declare(strict_types=1);

namespace App\Http\Requests\ItemWaitlists;

use App\Enums\Items\ItemWaitlistEntryState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the entries on an item's waitlist (docs/design.md SVC-10): those in one state, or
 * all, a page at a time.
 */
#[Describes('Only entries in this state.', field: 'state')]
#[Filter('state')]
final class ListItemWaitlistEntriesRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(ItemWaitlistEntryState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only entries in this state; null for all.
     */
    public function state(): ?ItemWaitlistEntryState
    {
        $state = $this->validated('state');

        return is_string($state) ? ItemWaitlistEntryState::from($state) : null;
    }
}
