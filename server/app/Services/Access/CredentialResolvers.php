<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialKind;
use App\Support\Access\ResolvedCredential;
use Illuminate\Container\Attributes\Singleton;

/**
 * Every kind of credential a reader may be shown, each with what finds whose it is (docs/design.md
 * ACC-4, SEC-10, LOG-3). The part that owns a kind adds its resolver once, under its case of
 * {@see AccessCredentialKind}, from its own service provider's `boot()`; phase 4 adds the badge, the
 * access card and the class pass the same way, and the access check changes no line.
 *
 * A part adds a closure that makes its resolver, so nothing a resolver depends on is built at boot in
 * every process: it is made the first time a credential is resolved, and once.
 *
 * {@see resolve()} asks every resolver, every time, in the order of the enum's cases, and answers the
 * first that found a person. It goes on asking after one has, so the work done for a text that is
 * nobody's is the work done for one that is somebody's, and the answer's time says nothing of which it
 * was (SEC-10). It answers nobody while no resolver is added. What was shown is a secret: this class
 * never logs it, keeps it, or puts it in an exception's message.
 *
 * One per process, so what the parts added is kept.
 */
#[Singleton]
final class CredentialResolvers
{
    /** @var array<string, \Closure(): CredentialResolver> What makes each kind's resolver, by the kind's value. */
    private array $makers = [];

    /** @var array<string, CredentialResolver> Each resolver made so far, by its kind's value. */
    private array $made = [];

    /**
     * Add the resolver of one kind of credential.
     *
     * @param  AccessCredentialKind  $kind  The kind it resolves, which its part owns.
     * @param  \Closure(): CredentialResolver  $resolver  What makes the resolver, called the first time a
     *                                                    credential is resolved.
     *
     * @throws \LogicException When a resolver of that kind is added already.
     */
    public function add(AccessCredentialKind $kind, \Closure $resolver): void
    {
        if (isset($this->makers[$kind->value])) {
            throw new \LogicException("The resolver of {$kind->value} is added twice: one part owns a kind of credential.");
        }
        $this->makers[$kind->value] = $resolver;
    }

    /**
     * Whose the text shown is: the first kind, in the order of the enum's cases, whose resolver found a
     * person, with every resolver asked.
     *
     * @param  string  $presented  What the reader was shown, exactly as it was scanned but for the line ending.
     * @param  \DateTimeImmutable  $at  The moment it was shown, in UTC.
     * @return ?ResolvedCredential Null where no resolver found a person, and while none is added.
     *
     * @throws \InvalidArgumentException When no text was shown.
     */
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('A credential is resolved only from text that was shown.');
        }
        $found = null;
        foreach ($this->kinds() as $kind) {
            $resolved = $this->resolverOf($kind)->resolve($presented, $at);
            $found ??= $resolved;
        }

        return $found;
    }

    /**
     * The kinds a resolver is added for, in the order of the enum's cases.
     *
     * @return list<AccessCredentialKind>
     */
    public function kinds(): array
    {
        $kinds = [];
        foreach (AccessCredentialKind::cases() as $kind) {
            if (isset($this->makers[$kind->value])) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    /**
     * The resolver of a kind that is added, made once.
     *
     * @param  AccessCredentialKind  $kind  The kind.
     */
    private function resolverOf(AccessCredentialKind $kind): CredentialResolver
    {
        return $this->made[$kind->value] ??= ($this->makers[$kind->value])();
    }
}
