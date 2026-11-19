<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Models\InstructorPay\InstructorEarningQuestion;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\InstructorPay\ConcurrentEarningQuestion;

/**
 * Questions on a line of earnings sent together (docs/design.md INS-7): each in a process of its own,
 * released together from a gate. Of two questions at once of one line, the lock of the line's row lets
 * one ask and the other find it questioned, refused as asked already, and never a server error. Of two
 * answers at once of one question, the lock of its row lets one answer it and the other find none to
 * answer.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class InstructorEarningQuestionRacesTest extends InstructorEarningQuestionsTestCase
{
    /** How many times two calls are run together. */
    private const int ROUNDS = 4;

    public function test_two_questions_at_once_of_one_line_ask_once(): void
    {
        $teacher = $this->people->withSignIn();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            [, $line] = $this->taughtLine($teacher, 1000);
            $gate = 'test.gate:earningQuestion-'.bin2hex(random_bytes(4));

            $answers = $this->runTogether($gate, [
                ConcurrentEarningQuestion::asking($line->public_id, $teacher->public_id, $gate),
                ConcurrentEarningQuestion::asking($line->public_id, $teacher->public_id, $gate),
            ]);

            sort($answers);
            $this->assertSame(['alreadyQuestioned', 'asked'], $answers);
            $this->assertSame(1, $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->count(), 'Asked once.');
        }
    }

    public function test_two_answers_at_once_of_one_question_answer_once(): void
    {
        $teacher = $this->people->withSignIn();
        [$treasurer] = $this->treasurer();
        for ($round = 0; $round < self::ROUNDS; $round++) {
            [, $line] = $this->taughtLine($teacher, 1000);
            $this->ask($line, $this->asInstructor($teacher))->assertStatus(200);
            $gate = 'test.gate:earningAnswer-'.bin2hex(random_bytes(4));

            $answers = $this->runTogether($gate, [
                ConcurrentEarningQuestion::answering($line->public_id, $treasurer->public_id, $gate),
                ConcurrentEarningQuestion::answering($line->public_id, $treasurer->public_id, $gate),
            ]);

            sort($answers);
            $this->assertSame(['answered', 'notFound'], $answers);
            $this->assertSame(1, $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $line->id)->whereNotNull('answered_at')->count(), 'Answered once.');
        }
    }

    /**
     * Start processes that wait at a gate, open it, and read what each printed.
     *
     * @param  string  $gate  The session lock the processes wait at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> What each printed, in the order started.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
