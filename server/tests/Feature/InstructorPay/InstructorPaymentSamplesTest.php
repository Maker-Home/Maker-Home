<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Ledger\LedgerOutsideMethod;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\InstructorPayment;
use App\Models\InstructorPay\InstructorPaymentLine;
use Database\Fixtures\Samples\InstructorPaymentSamples;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSize;

/**
 * The sample set's chapter of what instructors were paid (docs/design.md INS-6): the first line of the set's
 * own class is paid by transfer, and of another sample instructor's lines the first is paid by check, the
 * second approved and left owed, the third and fourth paid by check and by transfer, each on a payment of its
 * own, and the fifth left waiting, so each status shows; a second load pays nothing.
 */
final class InstructorPaymentSamplesTest extends InstructorPaymentsTestCase
{
    public function test_a_load_pays_by_check_and_by_transfer_and_leaves_a_line_owed_and_one_waiting(): void
    {
        $teacher = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        [, $own] = $this->taughtLine($teacher);
        $theirs = [];
        foreach ([1000, 2000, 3000, 4000, 5000] as $fee) {
            [, $theirs[]] = $this->taughtLine($other, $fee, approved: false);
        }
        $context = new SampleContext(SampleSize::whole(), new \DateTimeImmutable, new \DateTimeImmutable);
        $context->people = [$teacher, $other];
        $context->admin = $this->people->withSignIn();
        $chapter = $this->app->make(InstructorPaymentSamples::class);

        $this->assertSame(4, $chapter->catchUp($context), 'The set\'s own line, and the other instructor\'s first, third and fourth.');
        $this->assertSame(0, $chapter->catchUp($context), 'A second load pays nothing.');

        $byTransfer = $this->instructorPaymentOf($own);
        $byCheck = $this->instructorPaymentOf($theirs[0]);
        $this->assertNotNull($byTransfer);
        $this->assertNotNull($byCheck);
        $this->assertSame([LedgerOutsideMethod::Transfer, LedgerOutsideMethod::Check], [$byTransfer->method, $byCheck->method]);
        $this->assertSame([$context->admin->id, $context->admin->id], [$byTransfer->recorded_by_person_id, $byCheck->recorded_by_person_id]);
        $later = [$this->instructorPaymentOf($theirs[2]), $this->instructorPaymentOf($theirs[3])];
        $this->assertSame([LedgerOutsideMethod::Check, LedgerOutsideMethod::Transfer], array_map(static fn (?InstructorPayment $payment): ?LedgerOutsideMethod => $payment?->method, $later), 'The third and fourth are paid by check and then by transfer, each on a payment of its own.');
        $this->assertNotSame($byCheck->id, $later[0]?->id);
        $this->assertSame(['paid', 'approved', 'paid', 'paid', 'waiting'], array_map(fn (InstructorEarning $line): string => (string) $this->readLine($line)['status'], $theirs));
    }

    /**
     * The payment a line is on; null for none.
     *
     * @param  InstructorEarning  $line  The line.
     */
    private function instructorPaymentOf(InstructorEarning $line): ?InstructorPayment
    {
        $paid = $this->stored(InstructorPaymentLine::class)->where('instructor_earning_id', $line->id)->first();

        return $paid === null ? null : $this->stored(InstructorPayment::class)->whereKey($paid->instructor_payment_id)->sole();
    }
}
