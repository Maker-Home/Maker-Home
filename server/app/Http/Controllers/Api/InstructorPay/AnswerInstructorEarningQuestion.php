<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Http\Requests\InstructorPay\AnswerInstructorEarningQuestionRequest;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Models\InstructorPay\InstructorEarning;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningQuestions;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Answer an instructor's question on a line of what they earned (docs/design.md INS-7): the treasurer
 * writes the answer, once, and the line leaves the queue of instructor pay where nothing else holds it.
 * The instructor reads the answer with the line. An integration key given the permission answers as the
 * treasurer does, and the question names the key as who answered it (API-22).
 */
final readonly class AnswerInstructorEarningQuestion
{
    /**
     * @param  InstructorEarningQuestions  $questions  Records the answer.
     * @param  InstructorEarningAnswers  $answers  The answer of the line.
     * @param  ActedByCaller  $actors  Who answers: the caller's person, or an integration key.
     */
    public function __construct(
        private InstructorEarningQuestions $questions,
        private InstructorEarningAnswers $answers,
        private ActedByCaller $actors,
    ) {}

    /**
     * Answer it.
     *
     * @param  AnswerInstructorEarningQuestionRequest  $request  The answer.
     * @param  InstructorEarning  $instructorEarningId  The line the path names.
     * @return Answer|Refusal The line with its question answered, or a refusal with code `notFound` where the
     *                        line has no question without an answer.
     */
    public function __invoke(AnswerInstructorEarningQuestionRequest $request, InstructorEarning $instructorEarningId): Answer|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $answered = $this->questions->answer($instructorEarningId, $request->note(), $by);

        return $answered instanceof Refusal ? $answered : $this->answers->one($instructorEarningId);
    }
}
