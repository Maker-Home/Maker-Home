<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Enums\Recovery\RecoveryCaseStatus;
use PHPUnit\Framework\TestCase;

/**
 * Where a case stands (docs/design.md PAY-22): retrying, waiting on the member and with the admins are
 * open; recovered and ended are not.
 */
final class RecoveryCaseStatusTest extends TestCase
{
    public function test_three_standings_are_open_and_two_are_not(): void
    {
        $open = array_values(array_filter(RecoveryCaseStatus::cases(), static fn (RecoveryCaseStatus $standing): bool => $standing->isOpen()));

        $this->assertSame([RecoveryCaseStatus::Retrying, RecoveryCaseStatus::WaitingOnMember, RecoveryCaseStatus::WithAdmins], $open);
    }
}
