<?php

declare(strict_types=1);

namespace App\Http\Requests\Blasts;

use App\Enums\Blasts\BlastStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the blasts (docs/design.md MSG-4): only blasts of one status, if wanted, and the page.
 */
#[Describes('Only blasts that stand so.', field: 'status')]
#[Filter('status')]
final class ListBlastsRequest extends ApiRequest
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
            'status' => ['sometimes', Rule::enum(BlastStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only blasts that stand so; null for all.
     */
    public function status(): ?BlastStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? BlastStatus::from($status) : null;
    }
}
