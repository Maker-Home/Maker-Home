<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Console\Front\HostFacts;

/**
 * Host facts a test chooses: which extensions PHP has, the account running the front, whether a person
 * is at the terminal, and the environment.
 */
final readonly class FixedHostFacts implements HostFacts
{
    /**
     * @param  list<string>  $extensions  The extensions this pretend PHP has.
     * @param  ?string  $account  The account as `<uid>:<gid>`, or null.
     * @param  bool  $interactive  Whether a person is at the terminal.
     * @param  array<string, string>  $environment  The pretend environment.
     */
    public function __construct(
        private array $extensions = [],
        private ?string $account = '1000:1000',
        private bool $interactive = false,
        private array $environment = [],
    ) {}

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
