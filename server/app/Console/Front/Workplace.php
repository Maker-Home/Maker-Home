<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * Where the server's PHP runs for the front: here, or in the mh-server container. And where the
 * frontend's runs: here, or in the mh-frontend container.
 *
 * The server's commands reach the database, which needs the PostgreSQL driver and the server's
 * environment. A host that has both (a production server) runs them directly. A developer's machine
 * usually lacks one or the other, and the server container always has both, so there the front hands
 * each command to `docker compose exec mh-server`, as the
 * host's own account so that what it writes into the checkout stays theirs, and passes the exit code
 * back. Inside the container `MH_IN_CONTAINER` is set, so a container without the driver is an error
 * and not a loop. An artisan command handed to the container is told the host's name and the account at
 * the terminal (`MH_OPERATOR_HOST`, `MH_OPERATOR_ACCOUNT`), so that the audit trail records a write from
 * the command line as made there, and not on the container (OPS-31).
 *
 * The frontend has no database, so what runs in its folder needs only the extensions Laravel needs. It
 * runs here when this PHP has them and this machine says it is a development or test machine
 * (`MH_ENVIRONMENT` is local or testing, which the frontend's test bootstrap asks for too), and
 * otherwise in mh-frontend, which mounts the frontend's folder alone at the same place.
 *
 * On a production host, the one that has the folder of the production environment file
 * (`/etc/makerhome`, production/README.md), which every account sees while only the service account's
 * group reads into it, every `docker compose` the front runs names the shared file and the production
 * file itself ({@see PRODUCTION_COMPOSE_FILES}), so the development file, which Docker Compose would otherwise merge
 * by itself, never reaches production, and names the environment file, from which the production file
 * hands each service its own variables. There Composer is not in the services' image, so it runs in the
 * one-shot tool service mh-composer. And there mh runs only as the account that owns the checkout, the
 * service account every container runs as: run as another account, it runs itself again as that one
 * through sudo ({@see accountToSwitchTo()}, {@see runAs()}), and where it cannot tell which account runs
 * it, it does nothing ({@see accountRefusal()}). A command handed to a container as root, or as nobody
 * the front could name, would write files the services cannot read, the token signing pair among them.
 */
final readonly class Workplace
{
    /** The server service, as the compose files name it. */
    public const string SERVICE = 'mh-server';

    /** Where the repository is mounted inside the containers. */
    public const string CONTAINER_ROOT = '/opt/makerhome';

    /** The frontend's folder, from the checkout's root. */
    public const string FRONTEND_FOLDER = 'referenceFrontend';

    /** The frontend's service, as the compose files name it. */
    public const string FRONTEND_SERVICE = 'mh-frontend';

    /** The compose files a production host names, from the checkout's root, in the order they merge. */
    public const array PRODUCTION_COMPOSE_FILES = ['compose.yml', 'production/compose.yml'];

    /** The host's one environment file, whose folder makes a host a production one. */
    public const string PRODUCTION_ENVIRONMENT_FILE = '/etc/makerhome/makerhome.env';

    /**
     * The first of the six files a production host kept its environment in before the one file, which
     * mh refuses to run beside while the one file is missing.
     */
    public const string EARLIER_ENVIRONMENT_FILE = '/etc/makerhome/server.env';

    /** Production's one-shot Composer service, as production/compose.yml names it. */
    public const string COMPOSER_SERVICE = 'mh-composer';

    /** The extensions the frontend's PHP needs. */
    public const array FRONTEND_EXTENSIONS = ['ctype', 'dom', 'mbstring', 'openssl', 'session', 'tokenizer', 'xml'];

    /**
     * @param  HostDetails  $host  The machine the front runs on.
     * @param  ProcessRunner  $processes  How programs are run.
     * @param  string  $root  The checkout's root on this machine.
     * @param  bool  $productionHost  Whether this host runs production's containers, under the production
     *                                compose file.
     * @param  string  $environmentFile  The host's environment file on a production host, read for which
     *                                   environment the host is.
     */
    public function __construct(
        private HostDetails $host,
        private ProcessRunner $processes,
        public string $root,
        public bool $productionHost = false,
        private string $environmentFile = self::PRODUCTION_ENVIRONMENT_FILE,
    ) {}

    /**
     * The environment a production host's own environment file names, `MH_ENVIRONMENT` in the section
     * both apps read, read here on the host, so it is known while no container runs, as a failed update can leave
     * them. The last assignment counts, as it does for the containers.
     *
     * @return ?string Null when the file cannot be read or names none, which is production.
     */
    public function productionEnvironment(): ?string
    {
        $text = @file_get_contents($this->environmentFile);
        if (! is_string($text) || preg_match_all('/^MH_ENVIRONMENT=(.*)$/m', $text, $found) === 0) {
            return null;
        }

        return trim((string) end($found[1]), " \t\r\"'");
    }

    /**
     * `docker compose` with the files this host runs under, then the words given: on a production host
     * the shared file and the production file by name, and the environment file, elsewhere Docker
     * Compose's own choice.
     *
     * @param  list<string>  $words  The compose command and its arguments.
     * @return list<string>
     */
    public function compose(array $words): array
    {
        $command = ['docker', 'compose'];
        if ($this->productionHost) {
            foreach (self::PRODUCTION_COMPOSE_FILES as $file) {
                array_push($command, '-f', $file);
            }
            array_push($command, '--env-file', self::PRODUCTION_ENVIRONMENT_FILE);
        }

        return [...$command, ...$words];
    }

    /**
     * Why mh may not run here at all: on a production host it runs only as the account that owns the
     * checkout, and only when it can tell which account runs it.
     *
     * @return ?string What to do instead; null when it may run, and always elsewhere.
     */
    public function accountRefusal(): ?string
    {
        if (! $this->productionHost) {
            return null;
        }
        if ($this->host->userAndGroup() === null || @fileowner($this->root) === false) {
            return 'on a production host mh runs only as the account that owns the checkout, and it cannot tell which account runs it here: PHP\'s posix extension is needed (production/README.md). Nothing was done.';
        }

        return null;
    }

    /**
     * The account mh must run as here and does not: on a production host, the account that owns the
     * checkout, when another one runs it.
     *
     * @return ?string The account's login name, or `#<id>` where it has none, as sudo takes it; null
     *                 when mh runs as it should, where it cannot tell ({@see accountRefusal()}), and always
     *                 elsewhere.
     */
    public function accountToSwitchTo(): ?string
    {
        if (! $this->productionHost) {
            return null;
        }
        $owner = @fileowner($this->root);
        $account = $this->host->userAndGroup();
        if ($account === null || $owner === false || (int) explode(':', $account)[0] === $owner) {
            return null;
        }
        $entry = function_exists('posix_getpwuid') ? posix_getpwuid($owner) : false;
        $name = is_array($entry) ? $entry['name'] : null;

        return is_string($name) && $name !== '' ? $name : '#'.$owner;
    }

    /**
     * Run mh again, with the same arguments, in the same working folder where it is in the checkout and
     * otherwise in the checkout's root (an admin's own folder may be closed to the account), as another
     * account, through `sudo -u <account> -H`, on the person's terminal. sudo itself asks for a password
     * where its rule says to, and its refusal is shown as it gives it. The environment file is the host's one, which the
     * run as that account finds by itself.
     *
     * @param  string  $account  The account, as sudo's `-u` takes it.
     * @param  list<string>  $arguments  Everything after `mh`.
     * @return int The exit code of mh as that account, or sudo's when it refused.
     */
    public function runAs(string $account, array $arguments): int
    {
        $folder = getcwd();
        $inCheckout = is_string($folder) && ($folder === $this->root || str_starts_with($folder, $this->root.'/'));

        return $this->processes->run(
            ['sudo', '-u', $account, '-H', '--', $this->host->phpBinary(), $this->root.'/mh', ...$arguments],
            $inCheckout ? $folder : $this->root,
        );
    }

    /**
     * Run Composer in a project's folder, on the person's terminal: in production's tool service on a
     * production host, and elsewhere where that folder's PHP runs.
     *
     * @param  list<string>  $arguments  Composer's arguments, such as `install --no-dev`.
     * @param  string  $folder  The project's folder, from the checkout's root.
     * @return int Composer's exit code.
     */
    public function composer(array $arguments, string $folder): int
    {
        if (! $this->productionHost) {
            return $this->run(['composer', ...$arguments], $folder);
        }
        $words = ['run', '--rm'];
        if (! $this->host->isInteractive()) {
            $words[] = '-T';
        }
        array_push($words, '-w', self::CONTAINER_ROOT.'/'.$folder, self::COMPOSER_SERVICE, 'composer', ...$arguments);

        return $this->processes->run($this->compose($words), $this->root);
    }

    /**
     * Whether commands are handed to the server container.
     *
     * @throws \RuntimeException When this is already the container and it lacks the driver.
     */
    public function usesContainer(): bool
    {
        if ($this->host->canRunServer()) {
            return false;
        }
        if ($this->host->variable('MH_IN_CONTAINER') !== null) {
            if ($this->host->hasExtension('pdo_pgsql')) {
                return false;
            }
            throw new \RuntimeException('This PHP has no pdo_pgsql driver, and it is already the server container: the image is missing the driver.');
        }

        return true;
    }

    /**
     * Whether a command in a folder is handed to a container: the frontend's to mh-frontend, any other
     * to mh-server.
     *
     * @param  string  $folder  The folder it runs in, from the checkout's root.
     *
     * @throws \RuntimeException When this is already the server container and it lacks the driver.
     */
    public function usesContainerFor(string $folder): bool
    {
        if ($folder !== self::FRONTEND_FOLDER) {
            return $this->usesContainer();
        }
        foreach (self::FRONTEND_EXTENSIONS as $extensionName) {
            if (! $this->host->hasExtension($extensionName)) {
                return true;
            }
        }

        return ! in_array($this->host->variable('MH_ENVIRONMENT'), ['local', 'testing'], true);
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
        if (! $this->usesContainerFor($folder)) {
            return $this->processes->run($this->localCommand($command), $this->root.'/'.$folder, $environment);
        }

        return $this->processes->run($this->containerCommand($command, $folder, $environment, $this->host->isInteractive()), $this->root);
    }

    /**
     * Run a program on this machine, in a folder of the checkout, on the person's terminal, and never in
     * a container: for the programs that are not PHP, such as Go, which the containers do not have.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $folder  The folder it runs in, from the checkout's root.
     * @return int Its exit code.
     */
    public function runHere(array $command, string $folder): int
    {
        return $this->processes->run($command, $this->root.'/'.$folder);
    }

    /**
     * Run a PHP-side program for its output.
     *
     * @param  list<string>  $command  The program and its arguments; `php` first for PHP.
     * @param  string  $folder  The folder it runs in, from the checkout's root.
     */
    public function capture(array $command, string $folder = 'server'): ProcessOutput
    {
        if (! $this->usesContainerFor($folder)) {
            return $this->processes->capture($this->localCommand($command), $this->root.'/'.$folder);
        }

        return $this->processes->capture($this->containerCommand($command, $folder, [], false), $this->root);
    }

    /**
     * Run several PHP-side programs beside each other for their output, each here or in its folder's
     * container as {@see self::run()} would run it, and hand on each one's result as it ends.
     *
     * @param  list<array{command: list<string>, folder: string, environment: array<string, string>}>  $programs  Each program and its arguments (`php` first for PHP), the folder it runs in from the checkout's root, and variables to set for it.
     * @param  int  $atOnce  The most that run at one time.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place in the list, what it gave, and the seconds it ran.
     */
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void
    {
        $prepared = [];
        foreach ($programs as $program) {
            $prepared[] = $this->usesContainerFor($program['folder'])
                ? ['command' => $this->containerCommand($program['command'], $program['folder'], $program['environment'], false), 'workingDirectory' => $this->root, 'environment' => []]
                : ['command' => $this->localCommand($program['command']), 'workingDirectory' => $this->root.'/'.$program['folder'], 'environment' => $program['environment']];
        }
        $this->processes->captureEach($prepared, $atOnce, $finished);
    }

    /** The memory an artisan command run by the front may use: the contract is read whole by several of them, and PHP's own limit for the command line is too small for it. */
    public const string ARTISAN_MEMORY = 'memory_limit=1G';

    /**
     * Run an artisan command on the person's terminal.
     *
     * @param  list<string>  $arguments  The command's name and its arguments.
     * @return int Its exit code.
     */
    public function artisan(array $arguments): int
    {
        return $this->run(['php', '-d', self::ARTISAN_MEMORY, 'artisan', ...$arguments], 'server', $this->operator());
    }

    /**
     * The host and the account at the terminal, as a server command handed to the container is told
     * them, the test suites' as an artisan command's; only what the platform can say, and nothing where
     * the command runs here, which knows them itself.
     *
     * @return array<string, string>
     *
     * @throws \RuntimeException When this is already the server container and it lacks the driver.
     */
    public function operator(): array
    {
        if (! $this->usesContainer()) {
            return [];
        }

        return array_filter(
            ['MH_OPERATOR_HOST' => $this->host->hostName(), 'MH_OPERATOR_ACCOUNT' => $this->host->accountName()],
            static fn (?string $detail): bool => $detail !== null,
        );
    }

    /**
     * Who runs the front, as a record kept on the host names them: the operating-system account at the
     * terminal, with the system admin's own where sudo switched to the service account (`admin as
     * makerhome`), on the host's name (OPS-31).
     */
    public function operatorAt(): string
    {
        return ($this->host->accountName() ?? 'unknown').' on '.($this->host->hostName() ?? 'unknown');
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
     * The command as handed to the container of its folder: mh-frontend for the frontend's, mh-server
     * for any other. Only the server container is told it is one, which its own check needs.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $folder  The folder it runs in, from the checkout's root.
     * @param  array<string, string>  $environment  Variables to set for it.
     * @param  bool  $withTerminal  Whether the container gets the person's terminal.
     * @return list<string>
     */
    private function containerCommand(array $command, string $folder, array $environment, bool $withTerminal): array
    {
        $wrapped = $this->compose(['exec']);
        if (! $withTerminal) {
            $wrapped[] = '-T';
        }
        $account = $this->host->userAndGroup();
        if ($account !== null) {
            array_push($wrapped, '--user', $account);
        }
        $frontend = $folder === self::FRONTEND_FOLDER;
        array_push($wrapped, '-e', 'HOME=/tmp');
        if (! $frontend) {
            array_push($wrapped, '-e', 'MH_IN_CONTAINER=1');
        }
        foreach ($environment as $variableName => $value) {
            array_push($wrapped, '-e', $variableName.'='.$value);
        }
        array_push($wrapped, '-w', self::CONTAINER_ROOT.'/'.$folder, $frontend ? self::FRONTEND_SERVICE : self::SERVICE, ...$command);

        return $wrapped;
    }
}
