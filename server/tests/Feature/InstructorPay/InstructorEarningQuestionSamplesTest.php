<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Models\InstructorPay\InstructorEarningQuestion;
use Database\Fixtures\Samples\InstructorEarningQuestionSamples;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSize;

/**
 * The sample set's chapter of the instructors' questions on their lines (docs/design.md INS-7): the first
 * line of the set's own class is questioned and waits for an answer, and another sample instructor's
 * second line is questioned and answered by the sample admin; a second load asks nothing.
 */
final class InstructorEarningQuestionSamplesTest extends InstructorEarningQuestionsTestCase
{
    public function test_a_load_leaves_one_question_waiting_and_one_answered(): void
    {
        $teacher = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        [, $own] = $this->taughtLine($teacher);
        $theirs = [];
        foreach ([1000, 2000] as $fee) {
            [, $theirs[]] = $this->taughtLine($other, $fee);
        }
        $context = new SampleContext(SampleSize::whole(), new \DateTimeImmutable, new \DateTimeImmutable);
        $context->people = [$teacher, $other];
        $context->admin = $this->people->withSignIn();
        $chapter = $this->app->make(InstructorEarningQuestionSamples::class);

        $this->assertSame(2, $chapter->catchUp($context));
        $this->assertSame(0, $chapter->catchUp($context), 'A second load asks nothing.');

        $waiting = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $own->id)->sole();
        $answered = $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $theirs[1]->id)->sole();
        $this->assertSame([$teacher->id, null], [$waiting->asked_by_person_id, $waiting->answered_at]);
        $this->assertSame([$other->id, $context->admin->id], [$answered->asked_by_person_id, $answered->answered_by_person_id]);
        $this->assertSame(0, $this->stored(InstructorEarningQuestion::class)->where('instructor_earning_id', $theirs[0]->id)->count());
    }
}
