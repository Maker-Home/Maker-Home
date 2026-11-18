<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Enums\Registrations\WaitlistEntryState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing places on waitlists (docs/design.md EVT-31): those in one state, or all, a page at
 * a time.
 */
#[Describes('Only places in this state.', field: 'state')]
#[Filter('state')]
final class ListWaitlistEntriesRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(WaitlistEntryState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only places in this state; null for all.
     */
    public function state(): ?WaitlistEntryState
    {
        $state = $this->validated('state');

        return is_string($state) ? WaitlistEntryState::from($state) : null;
    }
}
