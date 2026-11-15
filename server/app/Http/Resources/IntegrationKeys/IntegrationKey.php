<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Support\IntegrationKeys\KeyHealthFacts;
use App\Support\IntegrationKeys\KeyStanding;
use App\Support\PublicId;

/**
 * An integration key, as the API gives it (docs/design.md API-22, INT-14, PRM-8): never with its text,
 * which is shown once, when it is made or replaced. Whether it is accepted, what it is for, what it holds, whether it
 * has outlived its maker, whether it reads personal data and its recent unusual uses are worked out when
 * asked, by the server, so a screen shows them and decides none of them. Its maker is named whole or not
 * at all (R129). A first-party frontend's key is shown as one, with the client it serves (API-17,
 * API-13), so a key that passes on sign-ins and has outlived its maker is seen for what it is. What it is
 * told to show while it waits, and what the program that last called with it said of itself, are shown
 * as they were typed and stated.
 */
final readonly class IntegrationKey
{
    /**
     * @param  PublicId  $id  The key's id.
     * @param  string  $publicId  The short public id that is part of the key, so that a key can be named in a list or a log without being shown.
     * @param  string  $name  What it is called.
     * @param  list<Permission>  $permissions  What it was given.
     * @param  ?\DateTimeInterface  $endsAt  When the key stops working. Always set on a key that reads personal data (PRM-12).
     * @param  ?PersonSummary  $madeBy  The person who made the key, or last replaced it: a replacement makes the replacer its maker (R71). Answered as the person kept where they were merged into another record, and null where they are gone or the caller may not see their name.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $lastCalledAt  When the key last called (INT-14).
     * @param  ?int  $expectedEverySeconds  Set where the key is expected to call at least this often.
     * @param  bool  $quiet  True where the key is expected to call and has not. Derived.
     * @param  ?\DateTimeInterface  $revokedAt  When it was revoked; null while it is not.
     * @param  IntegrationKeyState  $state  Whether the key is accepted now. Derived.
     * @param  IntegrationKeyKind  $kind  What the key is for, from what it was given. A frontend's key is shown by a frontend on every call, so revoking or replacing it stops that frontend until it is given the new value (API-17). Derived.
     * @param  list<Permission>  $permissionsHeld  The permissions the key holds at this moment: for a key given chosen permissions, those its maker's roles still give, and none while its maker is suspended (R71). Empty where the key is not working. Derived.
     * @param  bool  $outlivesMaker  True where the key is working and its maker is gone, suspended or no longer holds every permission the key was given (PRM-8). False for a key that is revoked or past its end, which has outlived nobody. Derived.
     * @param  bool  $readsPersonalData  True where one of its permissions reads personal data (PRM-12). Derived.
     * @param  list<KeyUnusualUse>  $unusualUses  The recent unusual uses counted about the key, the newest first: a call from a new address, a day far above its norm (SEC-28).
     * @param  bool  $firstParty  True where the key is a first-party frontend's: a frontend's key that holds `system.signIn.pass`, so the frontend that holds it may pass on what a person typed to sign in, to prove it is them, or to change how they sign in (API-13). Derived.
     * @param  ?PublicId  $clientId  The registered client a first-party frontend's key serves, set when it was made and never changed; null for every other key. The client's removal revokes the key (API-17).
     * @param  IntegrationKeyScreen  $screen  What the thing behind the key is told to show while it waits, as an admin set it.
     * @param  ?string  $clientName  The name of the program that made the key's last call, as the call stated it, the first product of its `User-Agent`; null where it stated none that fits, or the key never called. Text the caller chose: shown as it is, and never a judgment of the program. Stamped with the last call, at most once a minute.
     * @param  ?string  $clientVersion  The version that program stated beside its name; null where it stated none, or no name.
     * @param  ?IntegrationKeyDemonstration  $demonstration  The demonstration the key is in, during which every access check from it is refused; null where it is in none, or the one it was in has ended.
     */
    public function __construct(
        public PublicId $id,
        public string $publicId,
        public string $name,
        public array $permissions,
        public ?\DateTimeInterface $endsAt,
        public ?PersonSummary $madeBy,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $lastCalledAt,
        public ?int $expectedEverySeconds,
        public bool $quiet,
        public ?\DateTimeInterface $revokedAt,
        public IntegrationKeyState $state,
        public IntegrationKeyKind $kind,
        public array $permissionsHeld,
        public bool $outlivesMaker,
        public bool $readsPersonalData,
        public array $unusualUses,
        public bool $firstParty,
        public ?PublicId $clientId,
        public IntegrationKeyScreen $screen,
        public ?string $clientName,
        public ?string $clientVersion,
        public ?IntegrationKeyDemonstration $demonstration,
    ) {}

    /**
     * The answer for a key.
     *
     * @param  IntegrationKeyRecord  $key  The key, saved.
     * @param  KeyHealthFacts  $health  When it last called and whether it is quiet.
     * @param  KeyStanding  $standing  Whether it is accepted, what it holds, and whether it outlives its maker.
     * @param  ?PersonSummary  $madeBy  Its maker, where the caller may see their name.
     * @param  list<KeyUnusualUse>  $unusualUses  Its recent unusual uses, the newest first.
     * @param  \DateTimeInterface  $now  The moment of the answer, against which a demonstration lasts.
     *
     * @throws \LogicException When the client the key names has an id of a shape no client is given.
     * @throws \InvalidArgumentException When the key's screen or demonstration holds what no setting of it writes.
     */
    public static function of(IntegrationKeyRecord $key, KeyHealthFacts $health, KeyStanding $standing, ?PersonSummary $madeBy, array $unusualUses, \DateTimeInterface $now): self
    {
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
            $key->kind(),
            $standing->held,
            $standing->outlivesMaker,
            array_filter($key->givenPermissions(), static fn (Permission $permission): bool => $permission->readsPersonalData()) !== [],
            $unusualUses,
            IntegrationKeyKind::marked($key->givenPermissions()),
            $key->client_id === null ? null : self::clientIdOf($key->client_id),
            IntegrationKeyScreen::of($key->screen()),
            $health->clientName,
            $health->clientVersion,
            IntegrationKeyDemonstration::of($key->demonstrationAt($now)),
        );
    }

    /**
     * A client's public id as the key records it.
     *
     * @param  string  $clientId  The id.
     *
     * @throws \LogicException When it is not of the shape a public id has.
     */
    private static function clientIdOf(string $clientId): PublicId
    {
        $id = PublicId::fromText($clientId);
        if (! $id instanceof PublicId) {
            throw new \LogicException('A key names a client by the public id it is registered under.');
        }

        return $id;
    }
}
