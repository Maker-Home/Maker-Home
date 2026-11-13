<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Where the server's PHP runs for the front: here, or in the mh-server container.
 *
 * The server's commands reach the database, which needs the PostgreSQL driver. A host that has it (a
 * production server) runs them directly. A developer's machine usually has not, and the server
 * container always has, so there the front hands each command to `docker compose exec mh-server`, as the
 * host's own account so that what it writes into the checkout stays theirs, and passes the exit code
 * back. Inside the container `MH_IN_CONTAINER` is set, so a container without the driver is an error
 * and not a loop. An artisan command handed to the container is told the host's name and the account at
 * the terminal (`MH_OPERATOR_HOST`, `MH_OPERATOR_ACCOUNT`), so that the audit trail records a write from
 * the command line as made there, and not on the container (OPS-31).
 */
final readonly class Workplace
{
    /** The server service, as the compose files name it. */
    public const string SERVICE = 'mh-server';

    /** Where the repository is mounted inside the containers. */
    public const string CONTAINER_ROOT = '/srv/makerhome';

    /**
     * @param  HostFacts  $host  The machine the front runs on.
     * @param  ProcessRunner  $processes  How programs are run.
     * @param  string  $root  The checkout's root on this machine.
     */
    public function __construct(
        private HostFacts $host,
        private ProcessRunner $processes,
        public string $root,
    ) {}

    /**
     * Whether commands are handed to the server container.
     *
     * @throws \RuntimeException When this is already the container and it lacks the driver.
     */
    public function usesContainer(): bool
    {
        if ($this->host->hasExtension('pdo_pgsql')) {
            return false;
        }
        if ($this->host->variable('MH_IN_CONTAINER') !== null) {
            throw new \RuntimeException('This PHP has no pdo_pgsql driver, and it is already the server container: the image is missing the driver.');
        }

        return true;
    }

    /**
     * Run a PHP-side program on the person's terminal: `php` is this PHP, or the container's.
     *
     * @param  list<string>  $command  The program and its arguments; `php` first for PHP.
     * @param  string  $folder  The folder it runs in, from the checkout's root: `server` or another.
     * @param  array<string, string>  $environment  Variables to set for it.
     * @return int Its exit code.
     */
    public function run(array $command, string $folder = 'server', array $environment = []): int
    {
        if (! $this->usesContainer()) {
            return $this->processes->run($this->localCommand($command), $this->root.'/'.$folder, $environment);
        }

        return $this->processes->run($this->containerCommand($command, $folder, $environment, $this->host->isInteractive()), $this->root);
    }

    /**
     * Run a PHP-side program for its output.
     *
     * @param  list<string>  $command  The program and its arguments; `php` first for PHP.
     * @param  string  $folder  The folder it runs in, from the checkout's root.
     */
    public function capture(array $command, string $folder = 'server'): ProcessOutput
    {
        if (! $this->usesContainer()) {
            return $this->processes->capture($this->localCommand($command), $this->root.'/'.$folder);
        }

        return $this->processes->capture($this->containerCommand($command, $folder, [], false), $this->root);
    }

    /**
     * Run an artisan command on the person's terminal.
     *
     * @param  list<string>  $arguments  The command's name and its arguments.
     * @return int Its exit code.
     */
    public function artisan(array $arguments): int
    {
        return $this->run(['php', 'artisan', ...$arguments], 'server', $this->usesContainer() ? $this->operator() : []);
    }

    /**
     * The host and the account at the terminal, as the container is told them; only what the platform
     * can say.
     *
     * @return array<string, string>
     */
    private function operator(): array
    {
        return array_filter(
            ['MH_OPERATOR_HOST' => $this->host->hostName(), 'MH_OPERATOR_ACCOUNT' => $this->host->accountName()],
            static fn (?string $fact): bool => $fact !== null,
        );
    }

    /**
     * The command as run here: `php` is this PHP.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @return list<string>
     */
    private function localCommand(array $command): array
    {
        if (($command[0] ?? null) === 'php') {
            $command[0] = $this->host->phpBinary();
        }

        return $command;
    }

    /**
     * The command as handed to the server container.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $folder  The folder it runs in, from the checkout's root.
     * @param  array<string, string>  $environment  Variables to set for it.
     * @param  bool  $withTerminal  Whether the container gets the person's terminal.
     * @return list<string>
     */
    private function containerCommand(array $command, string $folder, array $environment, bool $withTerminal): array
    {
        $wrapped = ['docker', 'compose', 'exec'];
        if (! $withTerminal) {
            $wrapped[] = '-T';
        }
        $account = $this->host->userAndGroup();
        if ($account !== null) {
            array_push($wrapped, '--user', $account);
        }
        array_push($wrapped, '-e', 'HOME=/tmp', '-e', 'MH_IN_CONTAINER=1');
        foreach ($environment as $variableName => $value) {
            array_push($wrapped, '-e', $variableName.'='.$value);
        }
        array_push($wrapped, '-w', self::CONTAINER_ROOT.'/'.$folder, self::SERVICE, ...$command);

        return $wrapped;
    }
}
