<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of an instructor's question on a line of what they earned (docs/design.md INS-7): what they
 * ask, in their words.
 */
#[Describes('What the instructor asks about the line, in their words.', field: 'note')]
#[Example(['note' => 'The class ran half an hour over. Should the second hour count?'])]
final class QuestionInstructorEarningRequest extends ApiRequest
{
    /** The longest note taken. */
    public const int MOST_WORDS = 2000;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:1', 'max:'.self::MOST_WORDS],
        ];
    }

    /**
     * What they ask.
     */
    public function note(): string
    {
        return (string) $this->validated('note');
    }
}
