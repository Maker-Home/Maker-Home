<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\People\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The writes of a line of an instructor's earnings take the tag of its row, since a line has no read of one
 * (docs/design.md API-26, PAY-21), the clock stopped: the treasurer's approval, answer and figure set, and the
 * instructor's question, are each refused without the tag, and from a tag another's act on the line moved
 * past, with nothing written and no audit entry, and taken from the current one, an approval, a question and
 * an answer answering the line with its new tag. An integration key is held to it as a person is.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class InstructorEarningTagsTest extends InstructorEarningQuestionsTestCase
{
    use GuardedWrites;

    /** What a key that approves, answers and sets the lines holds, as the treasurer does. */
    private const array TREASURER = [Permission::MoneyInstructorPayView, Permission::MoneyInstructorPayManage, Permission::EventsCourseView, Permission::EventsEventViewAll, Permission::MembersPersonView];

    public function test_each_of_the_treasurers_writes_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $teacher = $this->people->withSignIn();
        [, $as] = $this->treasurer();

        $this->assertRefusedWithoutTag($this->treasurers($teacher), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->treasurers($teacher), $as);
    }

    public function test_the_instructors_question_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $teacher = $this->people->withSignIn();
        $own = '/api/v1/people/'.$teacher->public_id.'/instructorEarnings';
        $writes = ['questionInstructorEarning' => [
            'record' => fn (): string => $this->pathOf($this->taughtLine($teacher, approved: false)[1]),
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/question', ['note' => self::NOTE], $headers),
            'meanwhile' => $this->approved(...),
            'stored' => $this->storedOf(...),
            'row' => $own,
        ]];

        $this->assertRefusedWithoutTag($writes, $this->asInstructor($teacher));
        $this->assertStaleRefusedAndCurrentTaken($writes, $this->asInstructor($teacher));
    }

    public function test_an_integration_key_is_held_to_the_tag_as_a_person_is(): void
    {
        $teacher = $this->people->withSignIn();
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::TREASURER));

        $this->assertGuardedFor($this->treasurers($teacher)['approveInstructorEarning'], $key, 'An integration key');
    }

    /**
     * Each of the treasurer's guarded writes of a line, on a line of a class of its own.
     *
     * @param  Person  $teacher  The instructor whose lines they are.
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed, row: string, answersOther?: bool}>
     */
    private function treasurers(Person $teacher): array
    {
        $waiting = fn (): string => $this->pathOf($this->taughtLine($teacher, approved: false)[1]);
        $questioned = function () use ($waiting, $teacher): string {
            $read = $waiting();
            $this->callOperationFromRead('PUT', $read.'/question', ['note' => self::NOTE], $this->asInstructor($teacher))->assertStatus(200);

            return $read;
        };
        $asked = function (string $read) use ($teacher): void {
            $this->callOperationFromRead('PUT', $read.'/question', ['note' => 'Was the second hour counted?'], $this->asInstructor($teacher))->assertStatus(200);
        };
        $row = '/api/v1/instructorEarnings';

        return [
            'approveInstructorEarning' => ['record' => $waiting, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/approval', headers: $headers), 'meanwhile' => $asked, 'stored' => $this->storedOf(...), 'row' => $row],
            'answerInstructorEarningQuestion' => ['record' => $questioned, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/question/answer', ['note' => self::ANSWER], $headers), 'meanwhile' => $this->approved(...), 'stored' => $this->storedOf(...), 'row' => $row],
            'correctInstructorEarning' => ['record' => $waiting, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/corrections', ['amount' => $this->amount(4000), 'reason' => 'The second hour was cut short.'], [...$headers, 'Idempotency-Key' => 'change-'.$this->unknownId()->value]), 'meanwhile' => $asked, 'stored' => $this->storedOf(...), 'row' => $row, 'answersOther' => true],
        ];
    }

    /**
     * The path the writes of a line name it by.
     *
     * @param  InstructorEarning  $line  The line.
     */
    private function pathOf(InstructorEarning $line): string
    {
        return '/api/v1/instructorEarnings/'.$line->public_id;
    }

    /**
     * Approve a line as another treasurer, meanwhile.
     *
     * @param  string  $read  The path of the line.
     */
    private function approved(string $read): void
    {
        $this->callOperationFromRead('PUT', $read.'/approval', headers: $this->treasurer()[1])->assertStatus(200);
    }

    /**
     * What is stored of a line, its approval and its questions, and how many lines its class has.
     *
     * @param  string  $read  The path of the line.
     * @return array<string, mixed>
     */
    private function storedOf(string $read): array
    {
        $line = DB::table('instructor_earnings')->where('public_id', basename($read))->first();

        return [
            'line' => (array) $line,
            'lines' => DB::table('instructor_earnings')->where('event_id', $line?->event_id)->count(),
            'approvals' => DB::table('instructor_earning_approvals')->where('instructor_earning_id', $line?->id)->count(),
            'questions' => DB::table('instructor_earning_questions')->where('instructor_earning_id', $line?->id)->get()->map(static fn (object $row): array => (array) $row)->all(),
        ];
    }
}
