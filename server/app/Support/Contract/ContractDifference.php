<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * One way an operation the code declares differs from its designed entry in the contract, on something
 * a caller depends on.
 */
final readonly class ContractDifference
{
    /**
     * @param  string  $operation  The operation, as `<operationId> (<METHOD> <path>)`.
     * @param  string  $where  Where in the operation, such as `responses.200.body.items[].endsAt.type`.
     * @param  string  $designed  What the designed contract says, as JSON; `(none)` where it says nothing.
     * @param  string  $built  What the code declares, as JSON; `(none)` where it declares nothing.
     */
    public function __construct(
        public string $operation,
        public string $where,
        public string $designed,
        public string $built,
    ) {}

    /**
     * The difference on one line.
     */
    public function line(): string
    {
        return "{$this->operation}  {$this->where}  designed {$this->designed}  built {$this->built}";
    }
}
