<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceWaitlists;

use App\Enums\Services\ServiceWaitlistEntryState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the entries on a service's waitlist (docs/design.md SVC-10): those in one state, or
 * all, a page at a time.
 */
#[Describes('Only entries in this state.', field: 'state')]
final class ListServiceWaitlistEntriesRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(ServiceWaitlistEntryState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only entries in this state; null for all.
     */
    public function state(): ?ServiceWaitlistEntryState
    {
        $state = $this->validated('state');

        return is_string($state) ? ServiceWaitlistEntryState::from($state) : null;
    }
}
