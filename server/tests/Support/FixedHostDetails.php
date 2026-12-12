<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\HostDetails;

/**
 * Host facts a test chooses: which extensions PHP has, the account running the front, whether a person
 * is at the terminal, the environment, and the machine's and the account's names.
 */
final readonly class FixedHostDetails implements HostDetails
{
    /**
     * @param  list<string>  $extensions  The extensions this pretend PHP has.
     * @param  ?string  $account  The account as `<uid>:<gid>`, or null.
     * @param  bool  $interactive  Whether a person is at the terminal.
     * @param  array<string, string>  $environment  The pretend environment.
     * @param  ?string  $hostName  The pretend machine's name, or null when it cannot say.
     * @param  ?string  $accountName  The pretend account's name, or null when it cannot say.
     * @param  int  $processors  How many processors the pretend machine has.
     */
    public function __construct(
        private array $extensions = [],
        private ?string $account = '1000:1000',
        private bool $interactive = false,
        private array $environment = [],
        private ?string $hostName = null,
        private ?string $accountName = null,
        private int $processors = 1,
    ) {}

    /**
     * The pretend machine's name.
     */
    #[\Override]
    public function hostName(): ?string
    {
        return $this->hostName;
    }

    /**
     * The pretend account's name.
     */
    #[\Override]
    public function accountName(): ?string
    {
        return $this->accountName;
    }

    /**
     * Whether the pretend PHP has the extension.
     *
     * @param  string  $extensionName  The extension's name.
     */
    #[\Override]
    public function hasExtension(string $extensionName): bool
    {
        return in_array($extensionName, $this->extensions, true);
    }

    /**
     * Whether the pretend machine runs the server itself: one given the driver is taken to be set up.
     */
    #[\Override]
    public function canRunServer(): bool
    {
        return in_array('pdo_pgsql', $this->extensions, true);
    }

    /**
     * The pretend account.
     */
    #[\Override]
    public function userAndGroup(): ?string
    {
        return $this->account;
    }

    /**
     * A fixed program name, so a test can assert on the command line.
     */
    #[\Override]
    public function phpBinary(): string
    {
        return 'php';
    }

    /**
     * Whether the pretend terminal has a person at it.
     */
    #[\Override]
    public function isInteractive(): bool
    {
        return $this->interactive;
    }

    /**
     * The pretend machine's processors.
     */
    #[\Override]
    public function processorCount(): int
    {
        return $this->processors;
    }

    /**
     * One pretend variable.
     *
     * @param  string  $variableName  The variable's name.
     */
    #[\Override]
    public function variable(string $variableName): ?string
    {
        $value = $this->environment[$variableName] ?? '';

        return $value === '' ? null : $value;
    }
}
