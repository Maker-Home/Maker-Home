<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\PlainDocumentText;

/**
 * The input of applying to teach a program (docs/design.md EVT-41): the program by its id, and what the
 * person knows of it, as plain text.
 */
#[Describes('The program applied for: in use, needing more instructors, and one the person is not an instructor of.', field: 'programId')]
#[Describes('What the person knows of the program, in a few words, for the admins who evaluate them.', field: 'note')]
#[Example(['programId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'note' => 'I have run the laser cutter at my last job for three years.'])]
final class ApplyToTeachRequest extends ApiRequest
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
            'programId' => ['required', 'string', ProgramFields::ID_PATTERN],
            'note' => ['required', 'string', 'min:1', 'max:'.SessionFields::NOTE_MAX, PlainDocumentText::body()],
        ];
    }

    /**
     * The program applied for, by its public id.
     */
    public function programId(): string
    {
        return (string) $this->validated('programId');
    }

    /**
     * What the person knows of the program.
     */
    public function note(): string
    {
        return (string) $this->validated('note');
    }
}
