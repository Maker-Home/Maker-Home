<?php

declare(strict_types=1);

namespace App\Http\Requests\ItemWaitlists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of joining the waitlist of an extra item (docs/design.md SVC-10): the item. Whether it is
 * offered is the operation's to answer, with `unknownReference`.
 */
#[Describes('The service to wait for a unit of.', field: 'itemId')]
#[Example(['itemId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
final class JoinItemWaitlistRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['itemId' => ['required', 'string', PlanFields::ID_PATTERN]];
    }

    /**
     * The public id of the item.
     */
    public function itemId(): string
    {
        return (string) $this->validated('itemId');
    }
}
