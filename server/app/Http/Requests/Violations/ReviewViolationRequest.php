<?php

declare(strict_types=1);

namespace App\Http\Requests\Violations;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of the board's review of a violation (docs/design.md VIO-5): its words.
 */
#[Describes('The board\'s decision, in its words, such as "Spoke with the person; no further act". The person is never given it.', field: 'words')]
#[Example(['words' => 'Spoke with the person; no further act.'])]
final class ReviewViolationRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['words' => ['required', 'string', 'min:1', 'max:2000', 'regex:/\S/']];
    }

    /**
     * The words, their spaces at the ends removed.
     */
    public function words(): string
    {
        return trim((string) $this->validated('words'));
    }
}
