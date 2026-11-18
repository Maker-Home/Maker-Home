<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;

/**
 * The input of checking a person in at a meeting of a class by hand (docs/design.md EVT-9): their
 * registration, the meeting, and whether they came late.
 */
#[Describes('The registration of the person checked in, one of this class\'s.', field: 'eventRegistrationId')]
#[Describes('The meeting of this class they are checked in at.', field: 'meetingId')]
#[Describes('Whether they came late.', field: 'late')]
#[InputDefault('late', false)]
#[Example(['eventRegistrationId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'meetingId' => 'Lr8nAy3OwS0uMc5XqZ9tJe'])]
final class CheckInRegistrationRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'eventRegistrationId' => ['required', 'string', EventFields::ID_PATTERN],
            'meetingId' => ['required', 'string', EventFields::ID_PATTERN],
            'late' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The registration's public id.
     */
    public function eventRegistrationId(): string
    {
        $value = $this->validated('eventRegistrationId');

        return is_string($value) ? $value : '';
    }

    /**
     * The meeting's public id.
     */
    public function meetingId(): string
    {
        $value = $this->validated('meetingId');

        return is_string($value) ? $value : '';
    }

    /**
     * Whether they came late: false where not sent.
     */
    public function late(): bool
    {
        return (bool) $this->validated('late', false);
    }
}
