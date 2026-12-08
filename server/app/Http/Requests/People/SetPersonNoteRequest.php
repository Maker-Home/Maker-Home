<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Documents\PlainDocumentText;

/**
 * The input of setting an admin's note on a person (docs/design.md ADM-2): the whole note, as plain text.
 */
#[Describes('The whole note, as plain text of up to 10,000 characters, in place of the one before. A tab and the end of a line are taken. Null clears it.', field: 'text')]
#[Example(['text' => 'Prefers to be called by text. Asked about storage for a large project.'])]
final class SetPersonNoteRequest extends ApiRequest
{
    /** The longest note, in characters. */
    public const int MOST_CHARACTERS = 10000;

    /**
     * The note.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'text' => ['present', 'nullable', 'string', 'max:'.self::MOST_CHARACTERS, PlainDocumentText::body()],
        ];
    }

    /**
     * The note, as sent; null to clear it.
     */
    public function text(): ?string
    {
        $text = $this->validated('text');

        return is_string($text) ? $text : null;
    }
}
