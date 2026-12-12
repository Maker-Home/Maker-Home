<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\OperatorDetails;

/**
 * Where a command was run from, as a test chooses.
 */
final readonly class FixedOperatorDetails implements OperatorDetails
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
