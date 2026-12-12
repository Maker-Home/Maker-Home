<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * The facts of the machine, the PHP and the process actually running.
 */
final readonly class SystemHostDetails implements HostDetails
{
    /**
     * @param  array<string, string>  $environment  The process's environment, as `getenv()` gives it.
     */
    public function __construct(private array $environment) {}

    /**
     * Whether this PHP has an extension loaded.
     *
     * @param  string  $extensionName  The extension's name.
     */
    #[\Override]
    public function hasExtension(string $extensionName): bool
    {
        return extension_loaded($extensionName);
    }

    /**
     * Whether this PHP has the PostgreSQL driver and this process has the server's environment.
     */
    #[\Override]
    public function canRunServer(): bool
    {
        return extension_loaded('pdo_pgsql') && ($this->environment['MH_ENCRYPTION_KEY'] ?? '') !== '';
    }

    /**
     * The running account as `<uid>:<gid>`.
     *
     * @return ?string Null without the posix extension.
     */
    #[\Override]
    public function userAndGroup(): ?string
    {
        if (! function_exists('posix_getuid') || ! function_exists('posix_getgid')) {
            return null;
        }

        return posix_getuid().':'.posix_getgid();
    }

    /**
     * The machine's own name.
     *
     * @return ?string Null when it cannot be read.
     */
    #[\Override]
    public function hostName(): ?string
    {
        $name = gethostname();

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * The running account's login name, or its numeric id when the account has no entry of its own.
     *
     * A command run through sudo as another account, as a named system admin runs `mh` as production's
     * service account (production/README.md), is named for both: the admin who signed in, then the
     * account it ran as (`admin as makerhome`), so the audit trail keeps the person's own account
     * (OPS-31). sudo states the first in `SUDO_USER`.
     *
     * @return ?string Null without the posix extension.
     */
    #[\Override]
    public function accountName(): ?string
    {
        if (! function_exists('posix_geteuid') || ! function_exists('posix_getpwuid')) {
            return null;
        }
        $id = posix_geteuid();
        $entry = posix_getpwuid($id);
        $name = is_array($entry) ? $entry['name'] : null;
        $account = is_string($name) && $name !== '' ? $name : (string) $id;
        $signedIn = $this->variable('SUDO_USER');

        return $signedIn !== null && $signedIn !== $account ? $signedIn.' as '.$account : $account;
    }

    /**
     * The PHP program running the front.
     */
    #[\Override]
    public function phpBinary(): string
    {
        return PHP_BINARY;
    }

    /**
     * Whether standard input and output are both a terminal.
     */
    #[\Override]
    public function isInteractive(): bool
    {
        return function_exists('posix_isatty') && posix_isatty(STDIN) && posix_isatty(STDOUT);
    }

    /**
     * How many processors are online, as the operating system says; one without the posix extension.
     */
    #[\Override]
    public function processorCount(): int
    {
        $count = function_exists('posix_sysconf') ? posix_sysconf(POSIX_SC_NPROCESSORS_ONLN) : false;

        return is_int($count) && $count > 0 ? $count : 1;
    }

    /**
     * One variable of the process's environment.
     *
     * @param  string  $variableName  The variable's name.
     * @return ?string Null when it is unset or empty.
     */
    #[\Override]
    public function variable(string $variableName): ?string
    {
        $value = $this->environment[$variableName] ?? '';

        return $value === '' ? null : $value;
    }
}
