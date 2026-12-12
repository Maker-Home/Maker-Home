<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Services\Audit\SystemOperatorDetails;
use App\Support\Audit\AuditPathViolation;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedHostDetails;

/**
 * The host and account a write from the command line records are decided by where the process runs
 * (docs/design.md OPS-31).
 */
final class SystemOperatorDetailsTest extends TestCase
{
    public function test_in_the_container_the_host_and_account_mh_stated_are_the_ones_recorded(): void
    {
        $facts = new SystemOperatorDetails(true, 'server-host', 'operator', new FixedHostDetails([], null, false, [], 'container-name', 'www-data'));

        $this->assertSame(['server-host', 'operator'], [$facts->host(), $facts->account()]);
    }

    public function test_in_the_container_with_nothing_stated_no_host_or_account_is_made_up(): void
    {
        $facts = new SystemOperatorDetails(true, null, ' ', new FixedHostDetails([], null, false, [], 'container-name', 'www-data'));

        foreach (['host' => $facts->host(...), 'account' => $facts->account(...)] as $fact => $read) {
            try {
                $read();
                $this->fail("The container's own {$fact} was recorded.");
            } catch (AuditPathViolation $refusal) {
                $this->assertStringContainsString("not told the {$fact}", $refusal->getMessage());
            }
        }
    }

    public function test_outside_the_container_a_stated_host_and_account_are_ignored(): void
    {
        $facts = new SystemOperatorDetails(false, 'someone-elses-host', 'someone-else', new FixedHostDetails([], null, false, [], 'server-host', '1000'));

        $this->assertSame(['server-host', '1000'], [$facts->host(), $facts->account()]);
    }

    public function test_outside_the_container_a_platform_that_cannot_say_is_recorded_as_unknown(): void
    {
        $facts = new SystemOperatorDetails(false, null, null, new FixedHostDetails);

        $this->assertSame(['unknown', 'unknown'], [$facts->host(), $facts->account()]);
    }
}
