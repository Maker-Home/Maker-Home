<?php

declare(strict_types=1);

namespace App\Http\Requests\Broadcasts;

use App\Enums\Broadcasts\BroadcastStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the broadcasts (docs/design.md MSG-4): only broadcasts of one status, if wanted, and the page.
 */
#[Describes('Only broadcasts that stand so.', field: 'status')]
#[Filter('status')]
final class ListBroadcastsRequest extends ApiRequest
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
            'status' => ['sometimes', Rule::enum(BroadcastStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only broadcasts that stand so; null for all.
     */
    public function status(): ?BroadcastStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? BroadcastStatus::from($status) : null;
    }
}
