<?php

declare(strict_types=1);

namespace Tests\Support\FrontendAuthenticators;

use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * An authenticator app's code checker that fails as the code is checked, for a test of what a failure
 * leaves behind: it makes secrets and addresses as the real one does and throws from `verify()`, with the
 * secret and the code it was handed among its arguments and nowhere else.
 */
final readonly class FailingCodeChecker implements TwoFactorAuthenticationProvider
{
    /**
     * @param  TwoFactorAuthenticationProvider  $real  The real checker, which makes secrets and addresses.
     */
    public function __construct(private TwoFactorAuthenticationProvider $real) {}

    /**
     * A new secret, from the real checker.
     */
    #[\Override]
    public function generateSecretKey(): string
    {
        return (string) $this->real->generateSecretKey();
    }

    /**
     * The address an app reads a secret from, from the real checker.
     *
     * @param  string  $companyName  The organization's name.
     * @param  string  $companyEmail  The person's name or address.
     * @param  string  $secret  The secret.
     */
    #[\Override]
    public function qrCodeUrl(mixed $companyName, mixed $companyEmail, mixed $secret): string
    {
        return (string) $this->real->qrCodeUrl($companyName, $companyEmail, $secret);
    }

    /**
     * Fail as the code is checked.
     *
     * @param  string  $secret  The secret.
     * @param  string  $code  The code.
     *
     * @throws \RuntimeException Always.
     */
    #[\Override]
    public function verify(mixed $secret, mixed $code): bool
    {
        throw new \RuntimeException('The code checker failed.');
    }
}
