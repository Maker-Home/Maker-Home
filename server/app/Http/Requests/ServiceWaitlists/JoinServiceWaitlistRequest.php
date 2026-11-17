<?php

declare(strict_types=1);

namespace App\Http\Requests\ServiceWaitlists;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of joining the waitlist of an extra service (docs/design.md SVC-10): the service. Whether it is
 * offered is the operation's to answer, with `unknownReference`.
 */
#[Describes('The service to wait for a unit of.', field: 'serviceId')]
#[Example(['serviceId' => 'Kq7mZx2NvR9tLb4WpY8sHd'])]
final class JoinServiceWaitlistRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['serviceId' => ['required', 'string', PlanFields::ID_PATTERN]];
    }

    /**
     * The public id of the service.
     */
    public function serviceId(): string
    {
        return (string) $this->validated('serviceId');
    }
}
