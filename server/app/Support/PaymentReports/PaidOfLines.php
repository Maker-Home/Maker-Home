<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

/**
 * What each payment paid of each line, as a refund reads it (docs/design.md PAY-10, PAY-42): the sum of
 * the payment's allocations to the line, less once what a void of the line gave back of the payment as
 * credit, however many allocations make up the sum.
 *
 * Pure: it reads nothing and keeps nothing.
 */
final readonly class PaidOfLines
{
    /**
     * What each payment paid of each line, less what a void gave back of it.
     *
     * @param  list<array{payment: int, line: int, amount: int}>  $allocations  Each allocation of a payment
     *                                                                          to a line, in the order
     *                                                                          made, in minor units.
     * @param  array<int, array<int, int>>  $givenBack  What a void gave back of each payment as credit, by
     *                                                  the payment's row key and then the line's, in minor units.
     * @return array<int, array<int, int>> By the payment's row key, then by the line's in the order the
     *                                     payment first paid it, in minor units.
     */
    public static function of(array $allocations, array $givenBack): array
    {
        $paid = [];
        foreach ($allocations as $allocation) {
            $paid[$allocation['payment']][$allocation['line']] = ($paid[$allocation['payment']][$allocation['line']] ?? 0) + $allocation['amount'];
        }
        foreach ($paid as $payment => $lines) {
            foreach ($lines as $line => $amount) {
                $paid[$payment][$line] = $amount - ($givenBack[$payment][$line] ?? 0);
            }
        }

        return $paid;
    }
}
