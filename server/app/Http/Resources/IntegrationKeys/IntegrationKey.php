<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Support\IntegrationKeys\KeyHealthFacts;
use App\Support\PublicId;

/**
 * An integration key, as the API gives it (docs/design.md API-22, INT-14): never with its text, which is
 * shown once, when it is made or replaced.
 */
final readonly class IntegrationKey
{
    /**
     * @param  PublicId  $id  The key's id.
     * @param  string  $publicId  The short public id that is part of the key, so that a key can be named in a list or a log without being shown.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it was given.
     * @param  ?\DateTimeInterface  $endsAt  When the key stops working. Always set on a key that reads personal data (PRM-12).
     * @param  PublicId  $madeByPersonId  The person who made it.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $lastCalledAt  When the key last called (INT-14).
     * @param  ?int  $expectedEverySeconds  Set where the key is expected to call at least this often.
     * @param  bool  $quiet  True where the key is expected to call and has not. Derived.
     * @param  ?\DateTimeInterface  $revokedAt  When it was revoked; null while it is not.
     */
    public function __construct(
        public PublicId $id,
        public string $publicId,
        public string $name,
        public array $permissions,
        public ?\DateTimeInterface $endsAt,
        public PublicId $madeByPersonId,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $lastCalledAt,
        public ?int $expectedEverySeconds,
        public bool $quiet,
        public ?\DateTimeInterface $revokedAt,
    ) {}

    /**
     * The answer for a key.
     *
     * @param  IntegrationKeyRecord  $key  The key, saved.
     * @param  KeyHealthFacts  $health  When it last called and whether it is quiet.
     *
     * @throws \LogicException When the stored maker is not a public id, which only a broken row can be.
     */
    public static function of(IntegrationKeyRecord $key, KeyHealthFacts $health): self
    {
        $madeBy = PublicId::fromText($key->made_by_person);
        if (! $madeBy instanceof PublicId) {
            throw new \LogicException('A key names the person who made it by their public id.');
        }

        return new self(
            $key->publicId(),
            $key->short_code,
            $key->name,
            $key->givenPermissions(),
            $key->ends_at,
            $madeBy,
            $key->created_at,
            $health->lastCalledAt,
            $key->expected_every_seconds,
            $health->quiet,
            $key->revoked_at,
        );
    }
}
