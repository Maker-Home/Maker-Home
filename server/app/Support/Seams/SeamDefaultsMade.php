<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Seams\SeamDefault;

/**
 * Every seam's default the application has made in this process (docs/design.md SEC-12, R312): the
 * container notes each class carrying {@see SeamDefault} as it makes one, whatever it was asked for, so a
 * default handed to a class that wraps it, and so still answering behind a class with no mark, is seen by
 * {@see WaitingSeams} and is not left serving for good. A default is noted once, by its class.
 */
final class SeamDefaultsMade
{
    /** @var array<class-string<SeamDefault>, true> Each default's class made so far, in the order made. */
    private array $made = [];

    /**
     * Note a default made.
     *
     * @param  SeamDefault  $default  The default.
     */
    public function note(SeamDefault $default): void
    {
        $this->made[$default::class] = true;
    }

    /**
     * The class of every default made so far, in the order they were made.
     *
     * @return list<class-string<SeamDefault>>
     */
    public function classes(): array
    {
        return array_keys($this->made);
    }
}
