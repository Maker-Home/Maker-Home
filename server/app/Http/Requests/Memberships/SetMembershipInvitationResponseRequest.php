<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\MembershipInvitationResponse;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\People\ReadsDateOfBirth;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of answering an invitation to take a place on a plan (docs/design.md MEM-2, D271, AGE-1): accept
 * or decline, and to accept, the person's date of birth.
 */
#[Describes('Accept the place, or decline it.', field: 'response')]
#[Describes('The day the person was born: a day no later than today. Needed to accept, and refused where it is not in the age group they were invited in on the day they were invited, or is not the date on their record. Written to their record where it holds none.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Example(['response' => 'accepted', 'dateOfBirth' => '1990-01-01'])]
final class SetMembershipInvitationResponseRequest extends ApiRequest
{
    use ReadsDateOfBirth;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'response' => ['required', 'string', Rule::enum(MembershipInvitationResponse::class)],
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
        ];
    }

    /**
     * The answer.
     */
    public function answer(): MembershipInvitationResponse
    {
        return MembershipInvitationResponse::from((string) $this->validated('response'));
    }

    /**
     * The date of birth given, `Y-m-d`; null where none was.
     */
    public function dateOfBirth(): ?string
    {
        return $this->sentDateOfBirth()?->format('Y-m-d');
    }
}
