<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\InstructorPay;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\InstructorPay\QuestionInstructorEarningRequest;
use App\Http\Resources\InstructorPay\InstructorEarning as Answer;
use App\Models\InstructorPay\InstructorEarning;
use App\Services\InstructorPay\InstructorEarningAnswers;
use App\Services\InstructorPay\InstructorEarningQuestions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Question a line of what one earned (docs/design.md INS-7): its instructor asks about it with a note, and
 * the line comes before the treasurer in the queue of instructor pay, whatever its status, until the
 * treasurer answers. Only the line's own instructor asks, through the relationship own, so the one who asks
 * is always a person. A line has one question without an answer at most; once it is answered, it may be
 * questioned again.
 */
final readonly class QuestionInstructorEarning
{
    /**
     * @param  InstructorEarningQuestions  $questions  Records the question.
     * @param  InstructorEarningAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The caller.
     */
    public function __construct(
        private InstructorEarningQuestions $questions,
        private InstructorEarningAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Ask.
     *
     * @param  QuestionInstructorEarningRequest  $request  What is asked.
     * @param  InstructorEarning  $instructorEarningId  The line the path names.
     * @return Answer|Refusal The line with its question, or a refusal: `alreadyQuestioned` while a question of
     *                        it waits for its answer; `unavailable` while the update that adds the questions
     *                        has not run.
     */
    public function __invoke(QuestionInstructorEarningRequest $request, InstructorEarning $instructorEarningId): Answer|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $asked = $this->questions->ask($instructorEarningId, $by, $request->note());

        return $asked instanceof Refusal ? $asked : $this->answers->one($instructorEarningId);
    }
}
