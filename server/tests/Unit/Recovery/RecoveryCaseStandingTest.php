<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Enums\Recovery\RecoveryCaseStanding;
use PHPUnit\Framework\TestCase;

/**
 * Where a case stands (docs/design.md PAY-22): retrying, waiting on the member and with the admins are
 * open; recovered and ended are not.
 */
final class RecoveryCaseStandingTest extends TestCase
{
    public function test_three_standings_are_open_and_two_are_not(): void
    {
        $open = array_values(array_filter(RecoveryCaseStanding::cases(), static fn (RecoveryCaseStanding $standing): bool => $standing->isOpen()));

        $this->assertSame([RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins], $open);
    }
}
