<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Console\Front\HostDetails;
use App\Console\Front\Workplace;
use App\Contracts\OperatorDetails;
use App\Support\Audit\AuditPathViolation;

/**
 * The host and the account a command really ran from, decided by where the process runs.
 *
 * In the server's container (which its image marks, read in `config/app.php`; nothing a caller's
 * `docker compose exec` supplies) the container's own name and account say nothing of the person at the
 * terminal, so the facts `mh` states are the answer ({@see Workplace} hands them in as
 * `MH_OPERATOR_HOST` and `MH_OPERATOR_ACCOUNT`). A command started there without them, such as by
 * `docker compose exec` without `mh`, cannot say who ran it, and no command-line actor is made for it:
 * the trail never records the container's name and account. Anywhere else the stated facts are ignored,
 * since anyone at the shell could set them, and the process's own machine and effective account are the
 * answer.
 */
final readonly class SystemOperatorDetails implements OperatorDetails
{
    /** What is recorded when the platform cannot say. */
    private const string UNKNOWN = 'unknown';

    /**
     * @param  bool  $inServerContainer  Whether this process runs in the server's container.
     * @param  ?string  $statedHost  The host `mh` stated, or null when none was.
     * @param  ?string  $statedAccount  The account `mh` stated, or null when none was.
     * @param  HostDetails  $process  This process's own machine and account.
     */
    public function __construct(
        private bool $inServerContainer,
        private ?string $statedHost,
        private ?string $statedAccount,
        private HostDetails $process,
    ) {}

    /**
     * In the container, the host stated; anywhere else, this machine's name.
     *
     * @throws AuditPathViolation In the container, when no host was stated.
     */
    #[\Override]
    public function host(): string
    {
        if ($this->inServerContainer) {
            return self::given($this->statedHost) ?? throw self::unstated('host');
        }

        return $this->process->hostName() ?? self::UNKNOWN;
    }

    /**
     * In the container, the account stated; anywhere else, the account this process runs as.
     *
     * @throws AuditPathViolation In the container, when no account was stated.
     */
    #[\Override]
    public function account(): string
    {
        if ($this->inServerContainer) {
            return self::given($this->statedAccount) ?? throw self::unstated('account');
        }

        return $this->process->accountName() ?? self::UNKNOWN;
    }

    /**
     * A stated fact, or null when none was stated.
     *
     * @param  ?string  $detail  The fact.
     */
    private static function given(?string $detail): ?string
    {
        return $detail === null || trim($detail) === '' ? null : $detail;
    }

    /**
     * The refusal of a command run in the container without the facts `mh` states.
     *
     * @param  string  $detail  `host` or `account`.
     */
    private static function unstated(string $detail): AuditPathViolation
    {
        return new AuditPathViolation("This command runs in the server's container and was not told the {$detail} at the terminal, so it cannot say who ran it and writes nothing (OPS-31). Run it through mh.");
    }
}
