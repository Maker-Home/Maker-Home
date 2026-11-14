<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Support\IntegrationKeys\KeyHealthFacts;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\PublicId;

/**
 * An integration key, as the API gives it (docs/design.md API-22, INT-14, PRM-8): never with its text,
 * which is shown once, when it is made or replaced. Whether it is accepted, what it holds, whether it
 * has outlived its maker and whether it reads personal data are worked out when asked, by the server, so
 * a screen shows them and decides none of them.
 */
final readonly class IntegrationKey
{
    /**
     * @param  PublicId  $id  The key's id.
     * @param  string  $publicId  The short public id that is part of the key, so that a key can be named in a list or a log without being shown.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it was given.
     * @param  ?\DateTimeInterface  $endsAt  When the key stops working. Always set on a key that reads personal data (PRM-12).
     * @param  PublicId  $madeByPersonId  The person who made the key, or last replaced it: a replacement makes the replacer its maker (R71).
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $lastCalledAt  When the key last called (INT-14).
     * @param  ?int  $expectedEverySeconds  Set where the key is expected to call at least this often.
     * @param  bool  $quiet  True where the key is expected to call and has not. Derived.
     * @param  ?\DateTimeInterface  $revokedAt  When it was revoked; null while it is not.
     * @param  IntegrationKeyState  $state  Whether the key is accepted now. Derived.
     * @param  list<Permission>  $permissionsHeld  The permissions the key holds at this moment: for a key given chosen permissions, those its maker's roles still give, and none while its maker is suspended (R71). Empty where the key is not working. Derived.
     * @param  bool  $outlivesMaker  True where the key's maker is suspended or no longer holds every permission the key was given (PRM-8). Derived.
     * @param  bool  $readsPersonalData  True where one of its permissions reads personal data (PRM-12). Derived.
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
        public IntegrationKeyState $state,
        public array $permissionsHeld,
        public bool $outlivesMaker,
        public bool $readsPersonalData,
    ) {}

    /**
     * The answer for a key.
     *
     * @param  IntegrationKeyRecord  $key  The key, saved.
     * @param  KeyHealthFacts  $health  When it last called and whether it is quiet.
     * @param  KeyStanding  $standing  Whether it is accepted, what it holds, and whether it outlives its maker.
     * @param  array<string, string>  $keptFor  A merged person's id to the kept person's, so a maker
     *                                          merged into another record is named as the person kept.
     *
     * @throws \LogicException When the stored maker is not a public id, which only a broken row can be.
     */
    public static function of(IntegrationKeyRecord $key, KeyHealthFacts $health, KeyStanding $standing, array $keptFor = []): self
    {
        $madeBy = PublicId::fromText($keptFor[$key->made_by_person] ?? $key->made_by_person);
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
            $standing->state,
            $standing->held,
            $standing->outlivesMaker,
            array_filter($key->givenPermissions(), static fn (Permission $permission): bool => $permission->readsPersonalData()) !== [],
        );
    }
}
