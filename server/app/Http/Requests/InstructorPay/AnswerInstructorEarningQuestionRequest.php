<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of the treasurer's answer to an instructor's question on a line of what they earned
 * (docs/design.md INS-7): the answer, in the treasurer's words.
 */
#[Describes('The answer to the instructor, in the words of who answers.', field: 'note')]
#[Example(['note' => 'It counts. The line is approved as it stands.'])]
final class AnswerInstructorEarningQuestionRequest extends ApiRequest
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
            'note' => ['required', 'string', 'min:1', 'max:'.QuestionInstructorEarningRequest::MOST_WORDS],
        ];
    }

    /**
     * The answer.
     */
    public function note(): string
    {
        return (string) $this->validated('note');
    }
}
