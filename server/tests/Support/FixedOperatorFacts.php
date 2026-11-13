<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\OperatorFacts;

/**
 * Where a command was run from, as a test chooses.
 */
final readonly class FixedOperatorFacts implements OperatorFacts
{
    /**
     * @param  string  $host  The host.
     * @param  string  $account  The operating-system account.
     */
    public function __construct(
        private string $host,
        private string $account,
    ) {}

    /**
     * The chosen host.
     */
    #[\Override]
    public function host(): string
    {
        return $this->host;
    }

    /**
     * The chosen account.
     */
    #[\Override]
    public function account(): string
    {
        return $this->account;
    }
}
