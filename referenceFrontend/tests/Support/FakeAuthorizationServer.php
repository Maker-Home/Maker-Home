<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\AuthorizationServer;
use App\Enums\SignInRefusal;
use App\Support\SignIn\TokenGrant;

/**
 * The server's token address as a test scripts it: each exchange and renewal answers the next
 * answer given, and every call is recorded.
 */
final class FakeAuthorizationServer implements AuthorizationServer
{
    /** @var list<array{0: string, 1: list<string>}> Each call: its name and its arguments. */
    public array $calls = [];

    /**
     * @param  list<TokenGrant|SignInRefusal>  $answers  What the exchanges and renewals answer, in order.
     */
    public function __construct(private array $answers = []) {}

    /**
     * The next answer.
     *
     * @param  string  $code  The code.
     * @param  string  $verifier  The secret.
     * @param  string  $redirectUri  The return address.
     */
    #[\Override]
    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): TokenGrant|SignInRefusal
    {
        $this->calls[] = ['exchange', [$code, $verifier, $redirectUri]];

        return $this->next();
    }

    /**
     * The next answer.
     *
     * @param  string  $refreshToken  The renewal value.
     */
    #[\Override]
    public function renew(#[\SensitiveParameter] string $refreshToken): TokenGrant|SignInRefusal
    {
        $this->calls[] = ['renew', [$refreshToken]];

        return $this->next();
    }

    /**
     * The next scripted answer.
     *
     * @throws \LogicException When the test scripted no more.
     */
    private function next(): TokenGrant|SignInRefusal
    {
        return array_shift($this->answers) ?? throw new \LogicException('The fake authorization server was asked more than it was scripted for.');
    }
}
