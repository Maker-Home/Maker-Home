<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceHoldings;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of taking an extra service, or of asking what a take would charge (docs/design.md SVC-2,
 * SVC-3): the term of the service, which says the service. Whether the term is offered is the operation's
 * to answer, with `unknownReference`.
 */
#[Describes('The term of the service to take, as the service lists it, which names the service and how often it is billed.', field: 'serviceTermId')]
#[Example(['serviceTermId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
final class TakeServiceRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['serviceTermId' => ['required', 'string', PlanFields::ID_PATTERN]];
    }

    /**
     * The public id of the term.
     */
    public function serviceTermId(): string
    {
        return (string) $this->validated('serviceTermId');
    }
}
