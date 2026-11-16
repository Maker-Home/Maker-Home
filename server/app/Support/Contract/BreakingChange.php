<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Contract\BreakingType;

/**
 * One change from the released contract that would break a client built on it (docs/design.md API-2).
 */
final readonly class BreakingChange
{
    /**
     * @param  BreakingType  $type  What type of break it is.
     * @param  string  $operation  The operation, as `<operationId> (<METHOD> <path>)`.
     * @param  string  $where  Where in the operation, such as `body.reason`.
     * @param  string  $released  What the released contract says, as JSON; `(none)` where it says nothing.
     * @param  string  $generated  What the code now declares, as JSON; `(none)` where it declares nothing.
     */
    public function __construct(
        public BreakingType $type,
        public string $operation,
        public string $where,
        public string $released,
        public string $generated,
    ) {}

    /**
     * The change on one line.
     */
    public function line(): string
    {
        return "{$this->type->value}  {$this->operation}  {$this->where}  released {$this->released}  generated {$this->generated}";
    }
}
