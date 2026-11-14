<?php

declare(strict_types=1);

namespace Tests\Support\Ledger;

use App\Contracts\Ledger\PaidLineHandler;
use App\Support\Ledger\PaidLine;

/**
 * A handler of paid lines for a test: it keeps each line it was handed, and throws instead when the test
 * says so, as a handler that meets something it did not expect would.
 */
final class RecordingPaidLineHandler implements PaidLineHandler
{
    /** @var list<PaidLine> Each line handed to it, in order. */
    public array $paid = [];

    /** Whether it throws. */
    public bool $throws = false;

    /**
     * Each line handed to it so far, in order.
     *
     * @return list<PaidLine>
     */
    public function lines(): array
    {
        return $this->paid;
    }

    /**
     * Keep the line, or throw.
     *
     * @param  PaidLine  $paid  The line paid in full.
     *
     * @throws \RuntimeException When the test says it throws.
     */
    #[\Override]
    public function paid(PaidLine $paid): void
    {
        if ($this->throws) {
            throw new \RuntimeException('The handler met something it did not expect.');
        }
        $this->paid[] = $paid;
    }
}
