<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\CredentialResolver;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;

/**
 * Resolves and uses a credential as the resolver it stands in for does, and once, just after its first
 * resolve, runs an act given by a test: inside a check, after the key has been authenticated and before
 * anything is locked, the moment at which an act sent at the same time from elsewhere would commit, made
 * the same each time (docs/design.md ACC-9).
 */
final class ActsAfterResolving implements CredentialResolver
{
    /** Whether the act has run. */
    private bool $acted = false;

    /**
     * @param  CredentialResolver  $resolver  The resolver it stands in for.
     * @param  \Closure(): void  $act  What runs once, after the first resolve.
     */
    public function __construct(
        private readonly CredentialResolver $resolver,
        private readonly \Closure $act,
    ) {}

    /**
     * Whose the text is, as the resolver it stands in for answers, with the act run after the first.
     *
     * @param  string  $presented  What was shown.
     * @param  \DateTimeImmutable  $at  The moment it was shown.
     */
    #[\Override]
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        $resolved = $this->resolver->resolve($presented, $at);
        if (! $this->acted) {
            $this->acted = true;
            ($this->act)();
        }

        return $resolved;
    }

    /**
     * Use a credential once, as the resolver it stands in for does.
     *
     * @param  ResolvedCredential  $credential  What resolve answered.
     * @param  \DateTimeImmutable  $at  The moment of the check.
     * @param  bool  $tellsNotice  Whether a notice the use tells is told now.
     */
    #[\Override]
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
    {
        return $this->resolver->useOnce($credential, $at, $tellsNotice);
    }
}
