<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Models\SignIn\SignInSession;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;

/**
 * The user provider both guards read (docs/design.md SSO-14, D167): Passport's token guard, for the subject a
 * token names, and the sign-in pages' session guard, for the id their browser session keeps. It finds a
 * sign-in session only while it is live ({@see SignInSessionRepository::isLive()}), so a token whose session has
 * ended, run out or whose person is suspended names nobody at its next use.
 *
 * It knows no credentials: no password or remember token ever reaches it, because the sign-in pages
 * prove the person themselves and then sign the session in.
 */
final readonly class SignInSessionProvider implements UserProvider
{
    /**
     * @param  SignInSessionRepository  $sessions  Finds a live session.
     */
    public function __construct(private SignInSessionRepository $sessions) {}

    /**
     * A live session by its public id.
     *
     * @param  string|int  $identifier  The session's public id; a number names nobody.
     */
    #[\Override]
    public function retrieveById(mixed $identifier): ?SignInSession
    {
        return is_string($identifier) ? $this->sessions->findLive($identifier) : null;
    }

    /**
     * Nobody: a session has no remember token.
     *
     * @param  string  $identifier  The session's id.
     * @param  string  $token  The remember token offered.
     */
    #[\Override]
    public function retrieveByToken(mixed $identifier, #[\SensitiveParameter] mixed $token): ?Authenticatable
    {
        return null;
    }

    /**
     * Nothing is kept: a session has no remember token.
     *
     * @param  Authenticatable  $user  The session.
     * @param  string  $token  The remember token offered.
     */
    #[\Override]
    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] mixed $token): void {}

    /**
     * Nobody: no credentials are checked here.
     *
     * @param  array<string, mixed>  $credentials  What was offered.
     */
    #[\Override]
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        return null;
    }

    /**
     * Never: no credentials are checked here.
     *
     * @param  Authenticatable  $user  The session.
     * @param  array<string, mixed>  $credentials  What was offered.
     */
    #[\Override]
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        return false;
    }

    /**
     * Nothing to rehash: a session has no password.
     *
     * @param  Authenticatable  $user  The session.
     * @param  array<string, mixed>  $credentials  What was offered.
     * @param  bool  $force  Whether to rehash whatever the hasher says.
     */
    #[\Override]
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void {}
}
