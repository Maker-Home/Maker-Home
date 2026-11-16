<?php

declare(strict_types=1);

namespace Tests\Support\Access;

use App\Contracts\Access\CredentialResolver;
use App\Enums\Access\AccessCredentialType;
use App\Support\Access\ResolvedCredential;
use App\Support\PublicId;

/**
 * A resolver of one type of credential for tests alone (docs/design.md ACC-4): it answers the person a
 * test said holds a text, and nobody for any other text, as its contract says. Like a real one it throws
 * for no text, writes nothing, and compares the text shown with every text it holds each time, so it does
 * the same work whether or not the text is one. It keeps the texts a test gave it, and counts how often it
 * was asked, so a test can see that a registry asks it every time.
 */
final class FakeCredentialResolver implements CredentialResolver
{
    /** @var list<array{text: string, personId: PublicId}> The texts it holds, each with its person. */
    private array $held = [];

    /** How many times it was asked. */
    private int $asked = 0;

    /**
     * @param  AccessCredentialType  $type  The type it resolves.
     */
    public function __construct(private readonly AccessCredentialType $type = AccessCredentialType::PrintedCode) {}

    /**
     * Say that a text is a working credential of this type, of a person.
     *
     * @param  string  $text  The text, as a reader would send it.
     * @param  PublicId  $personId  The person it belongs to.
     */
    public function holds(#[\SensitiveParameter] string $text, PublicId $personId): void
    {
        $this->held[] = ['text' => $text, 'personId' => $personId];
    }

    /**
     * The person a test said holds the text, compared with every text held; null for any other.
     *
     * @param  string  $presented  What was shown.
     * @param  \DateTimeImmutable  $at  The moment, which a fake does not read.
     *
     * @throws \InvalidArgumentException When no text was shown.
     */
    #[\Override]
    public function resolve(#[\SensitiveParameter] string $presented, \DateTimeImmutable $at): ?ResolvedCredential
    {
        if ($presented === '') {
            throw new \InvalidArgumentException('A credential is resolved only from text that was shown.');
        }
        $this->asked++;
        $found = null;
        foreach ($this->held as $held) {
            if (hash_equals($held['text'], $presented) && $found === null) {
                $found = new ResolvedCredential($this->type, $held['personId']);
            }
        }

        return $found;
    }

    /**
     * How many times it was asked to resolve a text, no text not counted.
     */
    public function timesAsked(): int
    {
        return $this->asked;
    }
}
