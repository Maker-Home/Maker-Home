<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\ProcessOutput;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedHostDetails;
use Tests\Support\RecordingProcessRunner;

/**
 * Where the front runs each command: on the host, in the server's container or in the frontend's, with the
 * files a production host names.
 */
final class WorkplaceTest extends TestCase
{
    public function test_a_host_with_the_driver_runs_artisan_itself(): void
    {
        $processes = new RecordingProcessRunner([4]);
        $workplace = new Workplace(new FixedHostDetails(['pdo_pgsql']), $processes, '/checkout');

        $this->assertFalse($workplace->usesContainer());
        $this->assertSame(4, $workplace->artisan(['mh:config:generate-key', '--key-version=2']));
        $this->assertSame(['php -d memory_limit=1G artisan mh:config:generate-key --key-version=2'], $processes->commandLines());
        $this->assertSame('/checkout/server', $processes->runs()[0]['workingDirectory']);
    }

    public function test_a_host_without_the_driver_hands_the_command_to_the_server_container(): void
    {
        $processes = new RecordingProcessRunner([2]);
        $workplace = new Workplace(new FixedHostDetails([], '1000:1000'), $processes, '/checkout');

        $this->assertSame(2, $workplace->run(['php', 'vendor/bin/phpunit'], 'server', ['XDEBUG_MODE' => 'coverage']));
        $this->assertSame(
            ['docker compose exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -e XDEBUG_MODE=coverage -w /opt/makerhome/server mh-server php vendor/bin/phpunit'],
            $processes->commandLines(),
        );
        $this->assertSame('/checkout', $processes->runs()[0]['workingDirectory']);
    }

    public function test_on_a_terminal_the_container_gets_the_terminal_too(): void
    {
        $processes = new RecordingProcessRunner;
        (new Workplace(new FixedHostDetails([], null, true), $processes, '/checkout'))->artisan(['mh:lint']);

        $this->assertSame(['docker compose exec -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server php -d memory_limit=1G artisan mh:lint'], $processes->commandLines());
    }

    public function test_an_artisan_command_in_the_container_is_told_the_host_and_the_account_at_the_terminal(): void
    {
        $processes = new RecordingProcessRunner;
        $host = new FixedHostDetails([], '1000:1000', false, [], 'server-host', 'operator');
        (new Workplace($host, $processes, '/checkout'))->artisan(['mh:oneoff:sample']);

        $this->assertSame(
            ['docker compose exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -e MH_OPERATOR_HOST=server-host -e MH_OPERATOR_ACCOUNT=operator -w /opt/makerhome/server mh-server php -d memory_limit=1G artisan mh:oneoff:sample'],
            $processes->commandLines(),
        );
    }

    public function test_a_capture_never_takes_the_terminal(): void
    {
        $processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'listed')]);
        $output = (new Workplace(new FixedHostDetails([], null, true), $processes, '/checkout'))->capture(['php', 'artisan', 'list']);

        $this->assertSame('listed', $output->output);
        $this->assertStringStartsWith('docker compose exec -T ', $processes->commandLines()[0]);
    }

    public function test_the_frontends_folder_runs_here_on_a_development_machine_whose_php_has_its_extensions(): void
    {
        $processes = new RecordingProcessRunner;
        $host = new FixedHostDetails(Workplace::FRONTEND_EXTENSIONS, '1000:1000', false, ['MH_ENVIRONMENT' => 'testing']);
        $workplace = new Workplace($host, $processes, '/checkout');

        $this->assertFalse($workplace->usesContainerFor('referenceFrontend'));
        $this->assertTrue($workplace->usesContainerFor('server'), 'The server still needs the driver.');
        $workplace->run(['php', 'vendor/bin/phpunit'], 'referenceFrontend');
        $this->assertSame(['php vendor/bin/phpunit'], $processes->commandLines());
        $this->assertSame('/checkout/referenceFrontend', $processes->runs()[0]['workingDirectory']);
    }

    public function test_the_frontends_folder_runs_in_its_own_container_without_an_extension_or_off_a_development_machine(): void
    {
        $missing = new FixedHostDetails(array_slice(Workplace::FRONTEND_EXTENSIONS, 1), null, false, ['MH_ENVIRONMENT' => 'local']);
        $production = new FixedHostDetails(Workplace::FRONTEND_EXTENSIONS);
        $processes = new RecordingProcessRunner;

        $this->assertTrue((new Workplace($missing, $processes, '/checkout'))->usesContainerFor('referenceFrontend'));
        $this->assertTrue((new Workplace($production, $processes, '/checkout'))->usesContainerFor('referenceFrontend'));
        (new Workplace($production, $processes, '/checkout'))->run(['php', 'vendor/bin/phpunit'], 'referenceFrontend', ['XDEBUG_MODE' => 'coverage']);
        $this->assertSame(
            ['docker compose exec -T --user 1000:1000 -e HOME=/tmp -e XDEBUG_MODE=coverage -w /opt/makerhome/referenceFrontend mh-frontend php vendor/bin/phpunit'],
            $processes->commandLines(),
        );
    }

    public function test_a_container_without_the_driver_is_an_error_and_not_a_loop(): void
    {
        $workplace = new Workplace(new FixedHostDetails([], null, false, ['MH_IN_CONTAINER' => '1']), new RecordingProcessRunner, '/checkout');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing the driver');
        $workplace->usesContainer();
    }

    public function test_a_production_host_names_the_shared_and_the_production_compose_files_and_the_environment_file_on_every_command(): void
    {
        $processes = new RecordingProcessRunner;
        $workplace = new Workplace(new FixedHostDetails([], '1000:1000'), $processes, '/checkout', true);
        $workplace->artisan(['mh:db:status']);

        $this->assertSame(
            ['docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server php -d memory_limit=1G artisan mh:db:status'],
            $processes->commandLines(),
        );
        $this->assertSame(['docker', 'compose', '-f', 'compose.yml', '-f', 'production/compose.yml', '--env-file', Workplace::PRODUCTION_ENVIRONMENT_FILE, 'up', '-d'], $workplace->compose(['up', '-d']));
        $this->assertSame(['docker', 'compose', 'up', '-d'], (new Workplace(new FixedHostDetails, $processes, '/checkout'))->compose(['up', '-d']));
        foreach (Workplace::PRODUCTION_COMPOSE_FILES as $file) {
            $this->assertFileExists(dirname(__DIR__, 5).'/'.$file);
        }
    }

    public function test_on_a_production_host_composer_runs_in_the_tool_service_and_elsewhere_where_the_folders_php_runs(): void
    {
        $processes = new RecordingProcessRunner([3]);
        $production = new Workplace(new FixedHostDetails([], '1000:1000', true), $processes, '/checkout', true);

        $this->assertSame(3, $production->composer(['install', '--no-dev'], 'referenceFrontend'));
        (new Workplace(new FixedHostDetails(['pdo_pgsql']), $processes, '/checkout'))->composer(['install'], 'server');
        $this->assertSame([
            'docker compose -f compose.yml -f production/compose.yml --env-file /etc/makerhome/makerhome.env run --rm -w /opt/makerhome/referenceFrontend mh-composer composer install --no-dev',
            'composer install',
        ], $processes->commandLines());
        $this->assertSame('/checkout', $processes->runs()[0]['workingDirectory']);
        $this->assertSame('/checkout/server', $processes->runs()[1]['workingDirectory']);
    }

    public function test_on_a_production_host_mh_runs_only_as_the_account_that_owns_the_checkout(): void
    {
        $checkout = sys_get_temp_dir();
        $owner = (int) fileowner($checkout);
        $processes = new RecordingProcessRunner;
        $owned = posix_getpwuid($owner);

        $asOwner = new Workplace(new FixedHostDetails([], $owner.':'.$owner), $processes, $checkout, true);
        $this->assertSame([null, null], [$asOwner->accountRefusal(), $asOwner->accountToSwitchTo()]);
        $asAnother = new Workplace(new FixedHostDetails([], ($owner + 1).':0'), $processes, $checkout, true);
        $this->assertSame([null, is_array($owned) ? $owned['name'] : '#'.$owner], [$asAnother->accountRefusal(), $asAnother->accountToSwitchTo()]);
        $this->assertStringContainsString('posix extension', (string) (new Workplace(new FixedHostDetails([], null), $processes, $checkout, true))->accountRefusal());
        $developer = new Workplace(new FixedHostDetails([], ($owner + 1).':0'), $processes, $checkout);
        $this->assertSame([null, null], [$developer->accountRefusal(), $developer->accountToSwitchTo()], 'A developer\'s machine asks nothing.');
    }
}
