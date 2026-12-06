<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Enums\System\LogLevel;

/**
 * Which stored log lines a search asks for (docs/design.md LOG-4): every condition given must hold.
 */
final readonly class LogFilter
{
    /**
     * @param  ?\DateTimeImmutable  $from  Only lines at or after this moment.
     * @param  ?\DateTimeImmutable  $to  Only lines before this moment.
     * @param  ?string  $requestId  Only the lines of this request.
     * @param  ?string  $personId  Only the lines of what this person did.
     * @param  ?LogLevel  $level  Only lines at this level or above.
     * @param  ?string  $id  Only the line of this id.
     * @param  ?string  $fingerprint  Only the lines of this fingerprint: the errors that are one item of the system faults queue.
     */
    public function __construct(
        public ?\DateTimeImmutable $from = null,
        public ?\DateTimeImmutable $to = null,
        public ?string $requestId = null,
        public ?string $personId = null,
        public ?LogLevel $level = null,
        public ?string $id = null,
        public ?string $fingerprint = null,
    ) {}
}
