<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Support\SignIn\PendingProofUses;
use PHPUnit\Framework\TestCase;

/**
 * The proofs a call is about to use (docs/design.md SEC-59): taken once, and gone after.
 */
final class PendingProofUsesTest extends TestCase
{
    public function test_what_is_named_is_taken_once(): void
    {
        $pending = new PendingProofUses;
        $pending->add(7);
        $pending->add(9);

        $this->assertSame([7, 9], $pending->take());
        $this->assertSame([], $pending->take());
    }
}
