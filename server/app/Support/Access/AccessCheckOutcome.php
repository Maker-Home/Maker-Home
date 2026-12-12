<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\Catalogue\HardwareType;

/**
 * What one access check came to (docs/design.md ACC-8, ACC-9): the decider's answer, the two lines a
 * reader shows for it, the session at a tool it opened, extended or ended, and the type of the hardware
 * the key that asked stands for, which decides whether its answer is the bare one (SEC-68). It holds
 * nothing of what was scanned.
 */
final readonly class AccessCheckOutcome
{
    /**
     * @param  AccessResult  $result  The decider's answer, or for a scan off, which asks no decider, the answer `sessionEnded`, never allowed.
     * @param  AccessLines  $lines  The words for it.
     * @param  string  $sessionId  The public id of the session the check opened, extended or ended; empty where it touched none.
     * @param  int  $seconds  How long the session now runs from the check, in seconds; 0 where it opened or extended none.
     * @param  ?HardwareType  $hardwareType  The type of the hardware the key that asked stands for; null for a caller that stands for none.
     */
    public function __construct(
        public AccessResult $result,
        public AccessLines $lines,
        public string $sessionId = '',
        public int $seconds = 0,
        public ?HardwareType $hardwareType = null,
    ) {}
}
