<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Enums\Ledger\LedgerExternalMethod;
use App\Models\InstructorPay\PersonEarning;
use App\Models\InstructorPay\PersonPayment;
use App\Models\InstructorPay\PersonPaymentLine;
use Database\Fixtures\Samples\PersonPaymentSamples;
use Database\Fixtures\Samples\SampleContext;
use Database\Fixtures\Samples\SampleSize;

/**
 * The sample set's chapter of what instructors were paid (docs/design.md INS-6): the first line of the set's
 * own class is paid by transfer, and of another sample instructor's lines the first is paid by check, the
 * second approved and left owed, the third and fourth paid by check and by transfer, each on a payment of its
 * own, and the fifth left waiting, so each status shows; a second load pays nothing.
 */
final class PersonPaymentSamplesTest extends PersonPaymentsTestCase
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
        $chapter = $this->app->make(PersonPaymentSamples::class);

        $this->assertSame(4, $chapter->catchUp($context), 'The set\'s own line, and the other instructor\'s first, third and fourth.');
        $this->assertSame(0, $chapter->catchUp($context), 'A second load pays nothing.');

        $byTransfer = $this->personPaymentOf($own);
        $byCheck = $this->personPaymentOf($theirs[0]);
        $this->assertNotNull($byTransfer);
        $this->assertNotNull($byCheck);
        $this->assertSame([LedgerExternalMethod::Transfer, LedgerExternalMethod::Check], [$byTransfer->method, $byCheck->method]);
        $this->assertSame([$context->admin->id, $context->admin->id], [$byTransfer->recorded_by_person_id, $byCheck->recorded_by_person_id]);
        $later = [$this->personPaymentOf($theirs[2]), $this->personPaymentOf($theirs[3])];
        $this->assertSame([LedgerExternalMethod::Check, LedgerExternalMethod::Transfer], array_map(static fn (?PersonPayment $payment): ?LedgerExternalMethod => $payment?->method, $later), 'The third and fourth are paid by check and then by transfer, each on a payment of its own.');
        $this->assertNotSame($byCheck->id, $later[0]?->id);
        $this->assertSame(['paid', 'approved', 'paid', 'paid', 'waiting'], array_map(fn (PersonEarning $line): string => (string) $this->readLine($line)['status'], $theirs));
    }

    /**
     * The payment a line is on; null for none.
     *
     * @param  PersonEarning  $line  The line.
     */
    private function personPaymentOf(PersonEarning $line): ?PersonPayment
    {
        $paid = $this->stored(PersonPaymentLine::class)->where('person_earning_id', $line->id)->first();

        return $paid === null ? null : $this->stored(PersonPayment::class)->whereKey($paid->person_payment_id)->sole();
    }
}
