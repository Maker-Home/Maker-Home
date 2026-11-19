<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Support\Access\CredentialUse;
use App\Support\Access\ResolvedCredential;
use Illuminate\Container\Attributes\Singleton;

/**
 * Every type of credential a reader may be shown, each with what finds whose it is (docs/design.md
 * ACC-4, SEC-10, LOG-3). The part that owns a type adds its resolver once, under its case of
 * {@see AccessCredentialType}, from its own service provider's `boot()`, as the printed code, the badge,
 * the class pass and the access card are.
 *
 * A part adds a closure that makes its resolver, so nothing a resolver depends on is built at boot in
 * every process: it is made the first time a credential is resolved, and once.
 *
 * {@see resolve()} asks every resolver, every time, in the order of the enum's cases, and answers the
 * first that found a person among the types the caller reads (ACC-24): a credential found of any other
 * type is nobody's, before anything is used, so a badge's code shown where badges are not read is not
 * used up. It goes on asking after one has found a person, and asks the resolvers of the types not read
 * too, so the work done for a text that is nobody's is the work done for one that is somebody's, and the
 * answer's time says nothing of which it was (SEC-10). It answers nobody while no resolver is added. {@see useOnce()} hands a credential found to
 * the resolver of its type, to be used once in the check's transaction. What was shown is a secret: this class
 * never logs it, keeps it, or puts it in an exception's message.
 *
 * One per process, so what the parts added is kept.
 */
#[Singleton]
final class CredentialResolvers
{
    /** @var array<string, \Closure(): CredentialResolver> What makes each type's resolver, by the type's value. */
    private array $makers = [];

    /** @var array<string, CredentialResolver> Each resolver made so far, by its type's value. */
    private array $made = [];

    /**
     * Add the resolver of one type of credential.
     *
     * @param  AccessCredentialType  $type  The type it resolves, which its part owns.
     * @param  \Closure(): CredentialResolver  $resolver  What makes the resolver, called the first time a
     *                                                    credential is resolved.
     *
     * @throws \LogicException When a resolver of that type is added already.
     */
    public function add(AccessCredentialType $type, \Closure $resolver): void
    {
        if (isset($this->makers[$type->value])) {
            throw new \LogicException("The resolver of {$type->value} is added twice: one part owns a type of credential.");
        }
        $this->makers[$type->value] = $resolver;
    }

    /**
     * Whose the text shown is: the first type read, in the order of the enum's cases, whose resolver
     * found a person, with every resolver asked, of the types not read as well.
     *
     * @param  string  $presented  What the reader was shown, exactly as it was scanned but for the line ending.
     * @param  \DateTimeImmutable  $at  The moment it was shown, in UTC.
     * @param  ?list<AccessCredentialType>  $types  The types the caller reads; null for every type.
     * @return ?ResolvedCredential Null where no resolver of a type read found a person, and while none is added.
     *
     * @throws \InvalidArgumentException When no text was shown.
     */
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at, ?array $types = null): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('A credential is resolved only from text that was shown.');
        }
        $found = null;
        foreach ($this->types() as $type) {
            $resolved = $this->resolverOf($type)->resolve($presented, $at);
            if ($types === null || in_array($type, $types, true)) {
                $found ??= $resolved;
            }
        }

        return $found;
    }

    /**
     * Use a credential found, once, by the resolver of its type, in the check's transaction.
     *
     * @param  ResolvedCredential  $credential  What {@see resolve()} answered, with no reason.
     * @param  \DateTimeImmutable  $at  The moment of the check, in UTC.
     * @param  bool  $tellsNotice  Whether a notice the use tells is told now; false keeps it owed.
     *
     * @throws \InvalidArgumentException When the credential carries a reason, or no resolver of its type is added.
     */
    public function useOnce(ResolvedCredential $credential, \DateTimeImmutable $at, bool $tellsNotice = true): CredentialUse
    {
        if ($credential->refusal !== null) {
            throw new \InvalidArgumentException('Only a credential that works is used.');
        }
        if (! isset($this->makers[$credential->type->value])) {
            throw new \InvalidArgumentException("No resolver of {$credential->type->value} is added.");
        }

        return $this->resolverOf($credential->type)->useOnce($credential, $at, $tellsNotice);
    }

    /**
     * The types a resolver is added for, in the order of the enum's cases.
     *
     * @return list<AccessCredentialType>
     */
    public function types(): array
    {
        $types = [];
        foreach (AccessCredentialType::cases() as $type) {
            if (isset($this->makers[$type->value])) {
                $types[] = $type;
            }
        }

        return $types;
    }

    /**
     * The resolver of a type that is added, made once.
     *
     * @param  AccessCredentialType  $type  The type.
     */
    private function resolverOf(AccessCredentialType $type): CredentialResolver
    {
        return $this->made[$type->value] ??= ($this->makers[$type->value])();
    }
}
