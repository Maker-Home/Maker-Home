<?php

declare(strict_types=1);

namespace Database\Fixtures\Samples;

use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorEarningQuestion;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarningQuestions;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * The instructors' questions on the sample lines of what they earned (docs/design.md INS-7), so the
 * treasurer's tab of questions shows one waiting and one answered: the instructor of the set's own
 * submitted class questions its first line, which waits for an answer; and another sample instructor
 * questions their second line, which the sample admin answers. It runs after the payments chapter, and
 * touches only the lines of sample people's classes. A line questioned already is left as it is, so a
 * second load adds nothing.
 */
final readonly class InstructorEarningQuestionSamples implements SampleChapter
{
    /** The sample member who teaches the class whose attendance is submitted, as the attendance chapter names them. */
    private const int TEACHER = 0;

    /**
     * @param  InstructorEarningQuestions  $questions  Asks and answers the questions.
     */
    public function __construct(private InstructorEarningQuestions $questions) {}

    /**
     * The chapter's key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorEarningQuestions';
    }

    /**
     * What it holds.
     */
    #[\Override]
    public function words(): string
    {
        return 'the instructors\' questions on what they earned, one answered';
    }

    /**
     * Nothing is made at the start of the walk.
     *
     * @param  SampleContext  $context  The load.
     */
    #[\Override]
    public function start(SampleContext $context): int
    {
        return 0;
    }

    /**
     * Nothing is done through the walk.
     *
     * @param  SampleContext  $context  The load.
     * @return list<SampleAction>
     */
    #[\Override]
    public function actions(SampleContext $context): array
    {
        return [];
    }

    /**
     * Question the first line of the set's own class, and the second line of another sample instructor
     * with its answer, each where it was never questioned.
     *
     * @param  SampleContext  $context  The load.
     *
     * @throws \LogicException When a question or an answer is refused, which the lines chosen never are.
     */
    #[\Override]
    public function catchUp(SampleContext $context): int
    {
        $teacher = $context->people[self::TEACHER] ?? null;
        if ($teacher === null) {
            return 0;
        }
        $made = 0;
        $taught = (new EventInstructor)->newQuery()->where('person_id', $teacher->id)->select('event_id');
        $class = (new Event)->newQuery()->whereIn('id', $taught)->whereNotNull('attendance_submitted_at')->orderByDesc('id')->first();
        $first = $class instanceof Event ? (new InstructorEarning)->newQuery()->where('event_id', $class->id)->where('person_id', $teacher->id)->orderBy('id')->first() : null;
        if ($first instanceof InstructorEarning && $this->neverQuestioned($first)) {
            $this->ask($first, $teacher, 'The transfer for this class has not reached my account yet. Which day was it sent?');
            $made++;
        }
        $others = array_values(array_filter($context->people, static fn (Person $person): bool => $person->id !== $teacher->id));
        $lines = (new InstructorEarning)->newQuery()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $others))->where('amount', '>', 0)->orderBy('id')->get()->all();
        $instructor = $lines === [] ? null : $lines[0]->person_id;
        $theirs = array_values(array_filter($lines, static fn (InstructorEarning $line): bool => $line->person_id === $instructor));
        if (count($theirs) < 2 || ! $this->neverQuestioned($theirs[1])) {
            return $made;
        }
        $person = array_values(array_filter($others, static fn (Person $other): bool => $other->id === $instructor))[0];
        $this->ask($theirs[1], $person, 'I taught this class with a longer project than usual. Is the fee the same?');
        $answered = $this->questions->answer($theirs[1], 'Yes, the fee is set for the class. It is approved and will be paid with the next payments.', ActedBy::person($context->admin()));
        if ($answered instanceof Refusal) {
            throw new \LogicException('A sample question is answered: '.$answered->devMessage);
        }

        return $made + 1;
    }

    /**
     * Whether a line was never questioned.
     *
     * @param  InstructorEarning  $line  The line.
     */
    private function neverQuestioned(InstructorEarning $line): bool
    {
        return ! (new InstructorEarningQuestion)->newQuery()->where('instructor_earning_id', $line->id)->exists();
    }

    /**
     * Question a line as its instructor.
     *
     * @param  InstructorEarning  $line  The line.
     * @param  Person  $instructor  Its instructor.
     * @param  string  $note  What they ask.
     *
     * @throws \LogicException When the question is refused.
     */
    private function ask(InstructorEarning $line, Person $instructor, string $note): void
    {
        $asked = $this->questions->ask($line, $instructor, $note);
        if ($asked instanceof Refusal) {
            throw new \LogicException('A sample line is questioned: '.$asked->devMessage);
        }
    }
}
