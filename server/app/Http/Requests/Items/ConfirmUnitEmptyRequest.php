<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of confirming a unit found empty (docs/design.md SVC-15): the line written of what was found in
 * it, if anything.
 */
#[Describes('What was found in the unit and what became of it; left out where there was nothing to say.', field: 'note')]
#[Example(['note' => 'Two jars of screws, kept on the lost and found shelf.'])]
final class ConfirmUnitEmptyRequest extends ApiRequest
{
    /** The longest line. */
    public const int NOTE_LENGTH = 500;

    /**
     * The one field, optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'note' => ['sometimes', 'string', 'min:1', 'max:'.self::NOTE_LENGTH],
        ];
    }

    /**
     * The line; null where none was sent.
     */
    public function note(): ?string
    {
        $note = $this->validated('note');

        return is_string($note) ? $note : null;
    }
}
