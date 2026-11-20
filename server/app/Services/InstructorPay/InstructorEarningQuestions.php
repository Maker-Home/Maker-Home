<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Enums\Catalogue\RefusalCode;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningQuestion;
use App\Models\People\Person;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * The one writer of the instructors' questions on their lines of earnings (docs/design.md INS-7, P7). An
 * instructor questions a line of theirs with a note, and the line comes before the treasurer in the queue
 * of instructor pay, whatever its status; the treasurer answers it, and it leaves the queue where nothing
 * else holds it there.
 *
 * - A line has at most one question without an answer. A question takes the line's row under a lock first,
 *   so two questions of one line at once record one, and the database holds it too, by a partial unique
 *   index. Once it is answered, the line may be questioned again.
 * - An answer takes the question without an answer under a lock of its row, so it is answered once. Who
 *   answered, a person or an integration key, is written to the pair of columns that keeps it.
 *
 * Each act is audited as every record is. While the migration that adds the table is pending, a question
 * is refused as unavailable and an answer finds none to answer.
 */
final readonly class InstructorEarningQuestions
{
    /** The words of the refusal of a second question while one waits for its answer. */
    public const string ALREADY_QUESTIONED = 'You already asked about this line. You can ask again once the treasurer answers.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each act runs in. Its default connection is asked at each call.
     * @param  PayArrangementTables  $tables  Whether the table is there yet.
     * @param  KeyColumns  $keyColumns  Writes who answered.
     * @param  ClockInterface  $clock  When an answer is given.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private PayArrangementTables $tables,
        private KeyColumns $keyColumns,
        private ClockInterface $clock,
    ) {}

    /**
     * Question a line, as its instructor.
     *
     * @param  InstructorEarning  $earning  The line.
     * @param  Person  $by  The instructor who asks.
     * @param  string  $note  What they ask.
     * @return InstructorEarningQuestion|Refusal A refusal: `unavailable` while the table is not there;
     *                                           `alreadyQuestioned` while a question of the line waits for its answer.
     */
    public function ask(InstructorEarning $earning, Person $by, string $note): InstructorEarningQuestion|Refusal
    {
        if (! $this->tables->questionsAreThere()) {
            return new Refusal(RefusalCode::Unavailable, "You can't ask about a line until the update finishes.", 'The migration that adds the questions on lines of earnings has not run.');
        }

        return $this->connections->connection()->transaction(static function () use ($earning, $by, $note): InstructorEarningQuestion|Refusal {
            InstructorEarning::query()->whereKey($earning->id)->lockForUpdate()->firstOrFail();
            if (InstructorEarningQuestion::query()->where('instructor_earning_id', $earning->id)->whereNull('answered_at')->exists()) {
                return new Refusal(RefusalCode::AlreadyQuestioned, self::ALREADY_QUESTIONED, 'The line has a question without an answer.');
            }
            $question = new InstructorEarningQuestion(['instructor_earning_id' => $earning->id, 'note' => $note, 'asked_by_person_id' => $by->id]);
            $question->save();

            return $question;
        });
    }

    /**
     * Answer the question of a line that waits for its answer.
     *
     * @param  InstructorEarning  $earning  The line.
     * @param  string  $answer  The answer.
     * @param  ActedBy  $by  Who answers: a person or a key.
     * @return InstructorEarningQuestion|Refusal A refusal with code `notFound` where the line has no question without an answer.
     */
    public function answer(InstructorEarning $earning, string $answer, ActedBy $by): InstructorEarningQuestion|Refusal
    {
        if (! $this->tables->questionsAreThere()) {
            return StandardRefusals::notFound();
        }

        return $this->connections->connection()->transaction(function () use ($earning, $answer, $by): InstructorEarningQuestion|Refusal {
            $question = InstructorEarningQuestion::query()->where('instructor_earning_id', $earning->id)->whereNull('answered_at')->lockForUpdate()->first();
            if (! $question instanceof InstructorEarningQuestion) {
                return StandardRefusals::notFound();
            }
            $question->answerOnce($answer, $this->keyColumns->columns($by, 'instructor_earning_questions', 'answered'), $this->clock->now());

            return $question;
        });
    }
}
