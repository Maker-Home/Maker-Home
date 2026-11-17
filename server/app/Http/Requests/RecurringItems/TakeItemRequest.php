<?php

declare(strict_types=1);

namespace App\Http\Requests\RecurringItems;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of taking an extra item, or of asking what a take would charge (docs/design.md SVC-2,
 * SVC-3): the term of the item, which says the item. Whether the term is offered is the operation's
 * to answer, with `unknownReference`.
 */
#[Describes('The term of the service to take, as the service lists it, which names the service and how often it is billed.', field: 'itemPriceId')]
#[Example(['itemPriceId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
final class TakeItemRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['itemPriceId' => ['required', 'string', PlanFields::ID_PATTERN]];
    }

    /**
     * The public id of the term.
     */
    public function itemPriceId(): string
    {
        return (string) $this->validated('itemPriceId');
    }
}
