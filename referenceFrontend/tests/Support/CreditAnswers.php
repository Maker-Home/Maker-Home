<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What of a payer's credit comes off an amount and what is then due, as the server answers them beside a
 * total, `creditApplied` and `amountDue` (docs/design.md PAY-32): for the tests that script a purchase or a
 * preview, which give no credit and the whole total due unless a test says otherwise.
 */
final class CreditAnswers
{
    /**
     * A purchase's answer with no credit coming off and its total due, where the answer gives neither, and
     * its tag where it gives none.
     *
     * @param  array<string, mixed>  $answer  The purchase as a test scripts it, with its price.
     * @return array<string, mixed>
     */
    public static function purchase(array $answer): array
    {
        $price = $answer['price'] ?? null;
        $total = is_array($price) && is_array($price['total'] ?? null) ? $price['total'] : ['amount' => 0, 'currency' => 'USD'];

        return self::off($total, ['etag' => '"r87ccea3d1fbb5065dea07da5f50fbfa1"', ...$answer]);
    }

    /**
     * An answer with no credit coming off an amount and that amount due, where the answer gives neither.
     *
     * @param  array<array-key, mixed>  $amount  The amount, before credit, as the answer gives it.
     * @param  array<string, mixed>  $answer  The answer.
     * @return array<string, mixed>
     */
    public static function off(array $amount, array $answer): array
    {
        // Merged, not written as one array, so the answer keeps its own tag, or none where it is no record (a quote).
        return array_merge(['creditApplied' => ['amount' => 0, 'currency' => $amount['currency'] ?? 'USD'], 'amountDue' => $amount], $answer);
    }
}
