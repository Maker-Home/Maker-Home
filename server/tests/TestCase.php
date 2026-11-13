<?php

declare(strict_types=1);

namespace Tests;

use App\Services\Audit\MigrationWindow;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The base of every test that boots the server application.
 *
 * Each test gets a freshly booted application. A test of the Feature suite also gets the run's own
 * database (Tests\TestRun): made the first time a Feature test starts, migrated once, dropped when the
 * run ends. There is no cleanup between tests: residue is by design, so a test makes what it needs under
 * names of its own and never depends on what another left. Time comes from `ClockInterface`, bound to
 * Carbon, so `travelTo()` moves it. A Unit test that needs no application extends PHPUnit's own TestCase.
 */
abstract class TestCase extends LaravelTestCase
{
    /**
     * Commands run for real: Laravel's console expectations need Mockery, which the server does not
     * carry. A test runs a command with {@see runCommand()} and asserts on what it printed.
     *
     * @var bool
     */
    #[\Override]
    public $mockConsoleOutput = false;

    /**
     * Boot the application, after making the run's database when this test needs it.
     */
    #[\Override]
    public function createApplication(): Application
    {
        if ($this->usesDatabase()) {
            TestRun::current()->prepareDatabase();
        }
        /** @var Application $app */
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    /**
     * Boot the application and, the first time in the run, migrate the run's database.
     *
     * @throws \RuntimeException When the migrations fail.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Each test's application has its own connections; close them with it, or a long run holds one
        // for every test and the server runs out.
        $this->beforeApplicationDestroyed(function (): void {
            foreach ($this->app->make('db')->getConnections() as $connection) {
                $connection->disconnect();
            }
        });

        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        // As artisan itself does, before anything makes artisan: a command a test runs, or registers and
        // then runs, starts with the events a real run has.
        $console->rerouteSymfonyCommandEvents();

        if ($this->usesDatabase() && TestRun::current()->claimMigration()) {
            // As the mh db commands run it: Laravel's own record of migrations is made before the migrator
            // says it has started, so the write guard is told this is migration work from the first.
            if ($this->app->make(MigrationWindow::class)->during(static fn (): int => $console->call('migrate', ['--force' => true])) !== 0) {
                throw new \RuntimeException('The run database did not migrate: '.$console->output());
            }
            // Migrating made services with the real collaborators, which a test then puts fakes in place
            // of; the test is given an application that has made none yet, as every later test is.
            $this->refreshApplication();
            $this->app->make(Kernel::class)->rerouteSymfonyCommandEvents();
        }
    }

    /**
     * Run an artisan command and keep what it printed.
     *
     * @param  string  $command  The command's name.
     * @param  array<string, mixed>  $parameters  Its arguments and options, as Artisan takes them.
     * @param  ?string  $typed  What a person at a terminal types, one answer a line; null runs it off a
     *                          terminal, with no questions asked.
     * @return array{0: int, 1: string} The exit code and the output.
     */
    protected function runCommand(string $command, array $parameters = [], ?string $typed = null): array
    {
        $input = new ArrayInput(['command' => $command, ...$parameters]);
        $input->setInteractive($typed !== null);
        if ($typed !== null) {
            $stream = fopen('php://memory', 'w+');
            if ($stream === false) {
                throw new \RuntimeException('A memory stream could not be opened.');
            }
            fwrite($stream, $typed);
            rewind($stream);
            $input->setStream($stream);
        }
        $output = new BufferedOutput;
        /** @var ConsoleKernel $console The application's own kernel, which the contract names. */
        $console = $this->app->make(Kernel::class);
        // As artisan itself does, so a command run here starts with the events a real run has.
        $exitCode = $console->rerouteSymfonyCommandEvents()->handle($input, $output);

        return [$exitCode, $output->fetch()];
    }

    /**
     * Whether this test needs the run's database: every test of the Feature suite does.
     */
    protected function usesDatabase(): bool
    {
        return str_starts_with(static::class, 'Tests\\Feature\\');
    }
}
