<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryCaseStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the cases of failed payments a person pays for (docs/design.md PAY-22, POR-6): the
 * statuses the list is kept to, as the list across people takes them, and the page.
 */
#[Describes(ListRecoveryCasesRequest::STATUS_DESCRIPTION, field: 'status')]
#[Filter('status')]
final class ListPersonRecoveryCasesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The page, then the statuses: the list took the page alone before it took statuses, so the
     * generated client keeps the page's fields where its callers pass them.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->pageRules(),
            'status' => ListRecoveryCasesRequest::statusRules(),
        ];
    }

    /**
     * The statuses the field names, each once, in the enum's order; none where it is left out.
     *
     * @return list<RecoveryCaseStatus>
     */
    public function statuses(): array
    {
        $value = $this->validated('status');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(RecoveryCaseStatus::cases(), static fn (RecoveryCaseStatus $status): bool => in_array($status->value, $named, true)));
    }
}
