<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * An operation as the contract writes it, with the named schemas its description defined: what an
 * answer of the operation is checked against. It is read from the code once and may be kept, since the
 * code does not change while a process runs.
 */
final readonly class DescribedOperation
{
    /**
     * @param  string  $label  How the operation is named in a message: `<operationId> (<METHOD> <path>)`.
     * @param  array<string, mixed>  $operation  The operation, as the contract writes it.
     * @param  array<string, array<string, mixed>>  $schemas  The named schemas defined by then, the frame's among them.
     */
    public function __construct(
        public string $label,
        public array $operation,
        public array $schemas,
    ) {}
}
