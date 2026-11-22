<?php

declare(strict_types=1);

namespace Tests\Support\Api\Operations;

/**
 * What renaming a thing answers: its name, and which run of the operation's code answered.
 */
final readonly class RunAgainAnswer
{
    /**
     * @param  string  $name  The thing's name, as renamed.
     * @param  int  $run  Which run of the operation's code this was, from 1.
     */
    public function __construct(
        public string $name,
        public int $run,
    ) {}
}
