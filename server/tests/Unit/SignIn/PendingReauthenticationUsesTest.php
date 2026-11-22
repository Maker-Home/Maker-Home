<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Support\SignIn\PendingReauthenticationUses;
use PHPUnit\Framework\TestCase;

/**
 * The reauthentications a call is about to use (docs/design.md SEC-59, API-28): read by each claim and still
 * named after, and taken once, and gone after.
 */
final class PendingReauthenticationUsesTest extends TestCase
{
    public function test_what_is_named_is_read_again_until_it_is_taken(): void
    {
        $pending = new PendingReauthenticationUses;
        $pending->add(7);

        $this->assertSame([7], $pending->all());
        $this->assertSame([7], $pending->all(), 'A try run again claims it again.');
        $this->assertSame([7], $pending->take());
        $this->assertSame([], $pending->all());
    }

    public function test_what_is_named_is_taken_once(): void
    {
        $pending = new PendingReauthenticationUses;
        $pending->add(7);
        $pending->add(9);

        $this->assertSame([7, 9], $pending->take());
        $this->assertSame([], $pending->take());
    }
}
