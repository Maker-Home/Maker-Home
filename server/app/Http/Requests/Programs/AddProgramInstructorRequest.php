<?php

declare(strict_types=1);

namespace App\Http\Requests\Programs;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\JudgedAsPath;

/**
 * The input of adding a person to a program's instructors (CERT-11): the person. Whether that
 * id names a person the caller may reach is the operation's to answer, as not found.
 */
#[Example(['personId' => 'Lt4wQ9zN'])]
#[Describes('The person added to the program\'s instructors.', field: 'personId')]
#[JudgedAsPath('personId', aboutPerson: true)]
final class AddProgramInstructorRequest extends ApiRequest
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
        return ['personId' => ['required', 'string', self::ID_PATTERN]];
    }

    /**
     * The person's public id.
     */
    public function personId(): string
    {
        return (string) $this->validated('personId');
    }
}
