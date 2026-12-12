<?php

declare(strict_types=1);

namespace Tests\Support\People;

use App\Contracts\People\GravatarLookup;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The Gravatar lookup for tests: it keeps every hash asked, in order, and answers each with the picture
 * the test serves for it, or none; once told to fail, it refuses every call as a service that gave no
 * answer. Nothing leaves the process.
 */
final class FakeGravatarLookup implements GravatarLookup
{
    /** @var list<string> Every hash asked, in order. */
    public array $asked = [];

    /** Whether every call is refused from now on. */
    public bool $failing = false;

    /** @var array<string, string> The picture served for each hash. */
    private array $pictures = [];

    /**
     * Answer the hash with a picture from now on.
     *
     * @param  string  $addressHash  The hash.
     * @param  string  $picture  The bytes.
     */
    public function serve(string $addressHash, string $picture): void
    {
        $this->pictures[$addressHash] = $picture;
    }

    /**
     * How many times a hash was asked.
     *
     * @param  string  $addressHash  The hash.
     */
    public function timesAsked(string $addressHash): int
    {
        return count(array_filter($this->asked, static fn (string $asked): bool => $asked === $addressHash));
    }

    /**
     * Keep the hash and answer it.
     *
     * @param  string  $addressHash  The hash.
     */
    #[\Override]
    public function getPicture(string $addressHash): string|Refusal|null
    {
        $this->asked[] = $addressHash;
        if ($this->failing) {
            return new Refusal(RefusalCode::Unavailable, 'Pictures can\'t be looked up now.', 'The test fails every lookup.');
        }

        return $this->pictures[$addressHash] ?? null;
    }
}
