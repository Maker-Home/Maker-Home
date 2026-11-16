<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Models\Payments\PaymentMethod;
use App\Services\Payments\PaymentMethods;
use App\Services\Recovery\RecoveryRetries;

/**
 * A retry day the charger refuses is asked once (docs/design.md PAY-9, PAY-21): the schedule, run every
 * hour of that day and the next, asks the charger for that day's retry one time, and orders no charge;
 * the next retry day is asked again.
 */
final class RefusedRetryDayTest extends RecoveryTestCase
{
    public function test_a_retry_day_the_charger_refuses_is_asked_once_and_the_next_day_is_asked_again(): void
    {
        $payer = $this->people->person();
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($payer, 'tryAgainLater');
        $case = $this->openCase($invoice, $charge);
        $method = $this->app->make(PaymentMethods::class)->savedFor($payer);
        $this->assertInstanceOf(PaymentMethod::class, $method);
        $this->app->make(PaymentMethods::class)->remove($method);
        $log = $this->recordedLog();
        $this->app->forgetInstance(RecoveryRetries::class);

        $this->travel(3)->days();
        foreach (range(1, 5) as $hour) {
            $this->runRetries();
            $this->travel(1)->hours();
        }
        $this->assertSame(1, $this->refusedRetries($log->entries(), $case->public_id), 'The refused day is asked once.');
        $this->travel(4)->days();
        $this->runRetries();
        $this->runRetries();

        $this->assertSame(2, $this->refusedRetries($log->entries(), $case->public_id), 'The next retry day is asked again, once.');
        $this->assertCount(1, $this->chargesOf($case), 'No charge is ordered on no saved method.');
    }

    /**
     * How many times a case's scheduled retry was refused, by the log.
     *
     * @param  list<array{level: string, message: string, context: array<string, mixed>}>  $entries  The log.
     * @param  string  $caseId  The case's public id.
     */
    private function refusedRetries(array $entries, string $caseId): int
    {
        return count(array_filter($entries, static fn (array $entry): bool => $entry['message'] === 'A scheduled retry of a case was not ordered' && ($entry['context']['recoveryCaseId'] ?? null) === $caseId));
    }
}
