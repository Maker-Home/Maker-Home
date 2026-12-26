<?php

declare(strict_types=1);

namespace App\Http\Requests\Guardians;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\JudgedAsPath;

/**
 * The input of putting a guardian on a person's record (AGE-8): the guardian. Whether that
 * id names a person the caller may reach is the operation's to answer, as a person in the path is answered.
 */
#[Example(['guardianPersonId' => 'Hn6bT2sW'])]
#[Describes('The guardian: an adult by a recorded date of birth.', field: 'guardianPersonId')]
#[JudgedAsPath('guardianPersonId')]
final class AddGuardianRequest extends ApiRequest
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['guardianPersonId' => ['required', 'string', self::ID_PATTERN]];
    }

    /**
     * The guardian's public id.
     */
    public function guardianPersonId(): string
    {
        return (string) $this->validated('guardianPersonId');
    }
}
