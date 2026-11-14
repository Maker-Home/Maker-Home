<?php

declare(strict_types=1);

namespace Tests\Support\SignInPages\Operations;

/**
 * A stand-in for the operation by which a signed-in person changes their own password, named as that
 * operation is, so a test can ask a fresh proof for it before the operation itself is built.
 */
final readonly class ChangeOwnPassword
{
    /**
     * Nothing to do.
     */
    public function __invoke(): null
    {
        return null;
    }
}
