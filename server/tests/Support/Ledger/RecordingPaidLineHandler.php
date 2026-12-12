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

    /** How many more times it throws before it keeps lines, where it does not always throw. */
    public int $throwsTimes = 0;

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
     * @throws \RuntimeException When the test says it throws, always or for some more times.
     */
    #[\Override]
    public function handlePaid(PaidLine $paid): void
    {
        if ($this->throwsTimes > 0) {
            $this->throwsTimes--;

            throw new \RuntimeException('The handler met something it did not expect.');
        }
        if ($this->throws) {
            throw new \RuntimeException('The handler met something it did not expect.');
        }
        $this->paid[] = $paid;
    }
}
