<?php

declare(strict_types=1);

namespace App\Http\Requests\Tasks;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of adding a note to a task (QUE-2): its text.
 */
#[Example(['text' => 'Called the guardian; they will come in on Saturday.'])]
#[Describes('What the note says, as plain text.', field: 'text')]
final class AddTaskNoteRequest extends ApiRequest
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
            'text' => ['required', 'string', 'min:1', 'max:2000'],
        ];
    }

    /**
     * The note, as the person wrote it.
     */
    public function text(): string
    {
        return (string) $this->validated('text');
    }
}
