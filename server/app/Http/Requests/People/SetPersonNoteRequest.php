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
#[Describes(self::TEXT_WORDS.' Null clears it.', field: 'text')]
#[Example(['text' => 'Prefers to be called by text. Asked about storage for a large project.'])]
final class SetPersonNoteRequest extends ApiRequest
{
    /** What the note is, on setting it and on making a person alike: in the contract. */
    public const string TEXT_WORDS = 'The whole note, as plain text of up to 10,000 characters, in place of the one before. A tab and the end of a line are taken.';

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
            'text' => ['present', ...self::textRules()],
        ];
    }

    /**
     * The rules of a note's text after its presence, which making a person holds its note to as well.
     *
     * @return list<mixed>
     */
    public static function textRules(): array
    {
        return ['nullable', 'string', 'max:'.self::MOST_CHARACTERS, PlainDocumentText::body()];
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
