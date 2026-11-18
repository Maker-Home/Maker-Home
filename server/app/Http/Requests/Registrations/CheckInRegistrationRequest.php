<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\PresentedCredentialInput;
use Illuminate\Validation\Validator;

/**
 * The input of checking a person in at a meeting of a class (docs/design.md EVT-9, POR-12), one of two
 * ways: by a tap on a name, their registration and whether they came late; or by a scan, the code the
 * person showed as it was scanned, a secret taken exactly as sent. One of the two is sent, never both.
 * Either way, an early check-in is taken once it is sent with `allowEarly`.
 */
#[Describes('The registration of the person checked in, one of this class\'s. Sent for a tap on a name, and never beside credential: one of the two is sent.', field: 'eventRegistrationId', checkedBeyondRules: true)]
#[Describes('The code the person showed, a badge or a class pass, exactly as it was scanned with the line ending stripped. Sent for a scan, and never beside eventRegistrationId: one of the two is sent. Any text is taken but one of spaces alone: a scan that is no code is answered credentialNotAccepted, never refused.', field: 'credential', checkedBeyondRules: true)]
#[Describes('The meeting of this class they are checked in at.', field: 'meetingId')]
#[Describes('Whether they came late. Taken with eventRegistrationId alone.', field: 'late', checkedBeyondRules: true)]
#[Describes(EventFields::EARLY_WORDS, field: 'allowEarly')]
#[InputDefault('late', false)]
#[Example(['eventRegistrationId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'meetingId' => 'Lr8nAy3OwS0uMc5XqZ9tJe'])]
#[PresentedCredentialInput('credential')]
final class CheckInRegistrationRequest extends ApiRequest
{
    /** The most characters a scanned code may have. */
    public const int LONGEST_CREDENTIAL = 2000;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'eventRegistrationId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'credential' => ['sometimes', 'string', 'min:1', 'max:'.self::LONGEST_CREDENTIAL],
            'meetingId' => ['required', 'string', EventFields::ID_PATTERN],
            'late' => ['sometimes', 'boolean'],
            ...EventFields::earlyRules(),
        ];
    }

    /**
     * The checks the rules cannot state: a registration or a scanned code, and never both; and whether they
     * came late only with a registration.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'eventRegistrationId' => function (Validator $validator): void {
                if (! $this->has('eventRegistrationId') && ! $this->has('credential')) {
                    $validator->errors()->add('eventRegistrationId', 'Send the registration of a name tapped, or the code scanned.');
                }
            },
            'credential' => function (Validator $validator): void {
                if ($this->has('eventRegistrationId') && $this->has('credential')) {
                    $validator->errors()->add('credential', 'Send the registration of a name tapped, or the code scanned, and not both.');
                }
            },
            'late' => function (Validator $validator): void {
                if ($this->has('late') && $this->has('credential')) {
                    $validator->errors()->add('late', 'A scan does not say whether they came late. Set it on their check-in afterwards.');
                }
            },
        ];
    }

    /**
     * The registration's public id; null for a scan.
     */
    public function eventRegistrationId(): ?string
    {
        $value = $this->validated('eventRegistrationId');

        return is_string($value) ? $value : null;
    }

    /**
     * The code as it was scanned, a secret; null for a tap on a name.
     */
    public function credential(): ?string
    {
        $value = $this->validated('credential');

        return is_string($value) ? $value : null;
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

    /**
     * Whether an early check-in is taken.
     */
    public function allowEarly(): bool
    {
        return EventFields::allowEarly($this);
    }
}
