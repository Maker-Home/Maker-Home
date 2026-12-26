<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryCaseState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the cases of failed payments a person pays for (PAY-22, POR-6): the
 * statuses the list is kept to, as the list across people takes them, and the page.
 */
#[Describes(ListRecoveryCasesRequest::STATUS_DESCRIPTION, field: 'state')]
#[Filter('state')]
final class ListPersonRecoveryCasesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The page, then the statuses, in that order: the generated client's parameters keep it.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->pageRules(),
            'state' => ListRecoveryCasesRequest::stateRules(),
        ];
    }

    /**
     * The statuses the field names, each once, in the enum's order; none where it is left out.
     *
     * @return list<RecoveryCaseState>
     */
    public function states(): array
    {
        $value = $this->validated('state');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(RecoveryCaseState::cases(), static fn (RecoveryCaseState $status): bool => in_array($status->value, $named, true)));
    }
}
