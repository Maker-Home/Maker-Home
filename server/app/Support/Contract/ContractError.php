<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * The contract cannot be written because the code does not declare something it needs: a rule with no
 * translation, a field with no type, a declaration the generator does not know. The message names each
 * operation and the thing; nothing is guessed in its place (docs/design.md API-1, D171).
 */
final class ContractError extends \RuntimeException
{
    /**
     * @param  list<string>  $problems  Each problem, as `<operation>: <what>`.
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct("The contract cannot be written:\n  ".implode("\n  ", $problems));
    }
}
