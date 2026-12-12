<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * What the front needs to know about the machine and process it runs in.
 */
interface HostDetails
{
    /**
     * Whether this PHP has an extension, such as `pdo_pgsql` or `xdebug`.
     *
     * @param  string  $extensionName  The extension's name.
     */
    public function hasExtension(string $extensionName): bool;

    /**
     * Whether this machine is set up to run the server's PHP itself: it has the PostgreSQL driver and
     * the server's environment (`MH_ENCRYPTION_KEY`, without which the server does not start). A
     * developer's machine may have the driver and still leave the environment to the containers.
     */
    public function canRunServer(): bool;

    /**
     * The operating-system account running the front, as `<uid>:<gid>`, so that what a container writes
     * into the checkout belongs to that account.
     *
     * @return ?string Null when the platform cannot say.
     */
    public function userAndGroup(): ?string;

    /**
     * The machine's own name, which the audit trail records for a write from the command line.
     *
     * @return ?string Null when the platform cannot say.
     */
    public function hostName(): ?string;

    /**
     * The name of the operating-system account running the front, which the audit trail records for a
     * write from the command line: its login name, or its numeric id when it has none.
     *
     * @return ?string Null when the platform cannot say.
     */
    public function accountName(): ?string;

    /**
     * The PHP program running the front, for running PHP again with the same version and settings.
     */
    public function phpBinary(): string;

    /**
     * Whether a person is at the terminal: standard input and output are both a terminal.
     */
    public function isInteractive(): bool;

    /**
     * How many processors this machine has online, at least one: one where it cannot say.
     */
    public function processorCount(): int;

    /**
     * One environment variable of the front's process.
     *
     * @param  string  $variableName  Such as `MH_ENVIRONMENT`.
     * @return ?string Null when it is unset or empty.
     */
    public function variable(string $variableName): ?string;
}
