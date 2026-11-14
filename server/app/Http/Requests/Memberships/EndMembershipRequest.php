<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;

/**
 * The input of ending an assigned membership early (docs/design.md MEM-11): the admin's reason, and the
 * new last day where it is not yesterday. Whether that day is one the membership can end on is the
 * operation's to answer; the input is well formed either way.
 */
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
