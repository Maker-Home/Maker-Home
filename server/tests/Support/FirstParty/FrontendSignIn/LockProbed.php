<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

/**
 * What the sample that tries its browser's lock found, for a test to read back.
 */
final readonly class LockProbed
{
    /**
     * @param  bool  $lockFree  Whether the lock on the browser's session could be taken while the operation ran.
     */
    public function __construct(public bool $lockFree) {}
}
