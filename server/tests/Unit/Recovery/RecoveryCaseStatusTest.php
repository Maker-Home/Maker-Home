<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Enums\Recovery\RecoveryCaseState;
use PHPUnit\Framework\TestCase;

/**
 * Where a case stands: which statuses are open (PAY-22).
 */
final class RecoveryCaseStatusTest extends TestCase
{
    public function test_three_standings_are_open_and_two_are_not(): void
    {
        $open = array_values(array_filter(RecoveryCaseState::cases(), static fn (RecoveryCaseState $standing): bool => $standing->isOpen()));

        $this->assertSame([RecoveryCaseState::Retrying, RecoveryCaseState::WaitingOnMember, RecoveryCaseState::WithAdmins], $open);
    }
}
