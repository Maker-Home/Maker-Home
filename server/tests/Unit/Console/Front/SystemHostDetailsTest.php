<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\SystemHostDetails;
use PHPUnit\Framework\TestCase;

/**
 * A machine runs the server's PHP itself only when it has both the PostgreSQL driver and the server's
 * environment: a developer's machine with the driver alone still hands commands to the container.
 */
final class SystemHostDetailsTest extends TestCase
{
    public function test_a_machine_without_the_servers_environment_does_not_run_the_server_itself(): void
    {
        $this->assertFalse((new SystemHostDetails([]))->canRunServer());
        $this->assertFalse((new SystemHostDetails(['MH_ENCRYPTION_KEY' => '']))->canRunServer());
    }

    public function test_a_machine_with_the_environment_runs_the_server_itself_when_it_has_the_driver(): void
    {
        $details = new SystemHostDetails(['MH_ENCRYPTION_KEY' => '1:'.str_repeat('0', 64)]);

        $this->assertSame(extension_loaded('pdo_pgsql'), $details->canRunServer());
    }

    public function test_a_command_run_through_sudo_names_the_person_who_signed_in_and_the_account_it_ran_as(): void
    {
        $plain = (new SystemHostDetails([]))->accountName();
        if ($plain === null) {
            $this->markTestSkipped('This PHP has no posix extension.');
        }

        $this->assertSame('someAdmin as '.$plain, (new SystemHostDetails(['SUDO_USER' => 'someAdmin']))->accountName());
        $this->assertSame($plain, (new SystemHostDetails(['SUDO_USER' => $plain]))->accountName(), 'sudo to one\'s own account names it once.');
        $this->assertSame($plain, (new SystemHostDetails(['SUDO_USER' => '']))->accountName());
    }
}
