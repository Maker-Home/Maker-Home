<?php

declare(strict_types=1);

namespace App\Http\Requests\Recovery;

use App\Enums\Recovery\RecoveryCaseStanding;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the cases of failed payments a person pays for (docs/design.md PAY-22, POR-6): the
 * standings the list is kept to, as the list across people takes them, and the page.
 */
#[Describes(ListRecoveryCasesRequest::STANDING_DESCRIPTION, field: 'standing')]
#[Filter('standing')]
final class ListPersonRecoveryCasesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The page, then the standings: the list took the page alone before it took standings, so the
     * generated client keeps the page's fields where its callers pass them.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->pageRules(),
            'standing' => ListRecoveryCasesRequest::standingRules(),
        ];
    }

    /**
     * The standings the field names, each once, in the enum's order; none where it is left out.
     *
     * @return list<RecoveryCaseStanding>
     */
    public function standings(): array
    {
        $value = $this->validated('standing');
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter(RecoveryCaseStanding::cases(), static fn (RecoveryCaseStanding $standing): bool => in_array($standing->value, $named, true)));
    }
}
