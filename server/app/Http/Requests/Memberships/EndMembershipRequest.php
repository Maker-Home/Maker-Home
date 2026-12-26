<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of ending a membership early (MEM-9, MEM-11): the admin's reason, and the
 * new last day where it is not yesterday. Whether that day is one the membership can end on is the
 * operation's to answer; the input is well formed either way.
 */
#[Example(['reason' => 'Asked to end the membership at the front desk.', 'endsOn' => '2030-05-04'])]
#[Describes('The new last day it runs, from yesterday on and no later than the end it has. Left out or null, yesterday, so it ends at once.', field: 'endsOn')]
#[Describes('Why it ends early, as the admin writes it.', field: 'reason')]
final class EndMembershipRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:1', 'max:2000'],
            'endsOn' => ['sometimes', 'nullable', 'string', PlanFields::DAY_FORMAT],
        ];
    }

    /**
     * Why, as the admin wrote it.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }

    /**
     * The new last day it runs, `Y-m-d`; null to end it at once.
     */
    public function endsOn(): ?string
    {
        $endsOn = $this->validated('endsOn');

        return is_string($endsOn) ? $endsOn : null;
    }
}
