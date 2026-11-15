<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Support\IntegrationKeys\KeyStanding;

/**
 * The state of the integration key that made the call, as the key itself reads it (docs/design.md
 * API-22, INT-14, D38): what it is called, what it may do now, how often it is expected to call, when it
 * ends, what it is told to show while it waits and the demonstration it is in. The same for every key. It names no person, not the
 * key's maker, none of its addresses and nothing of another key.
 */
final readonly class CurrentIntegrationKey
{
    /**
     * @param  string  $name  What the admin called this key, at most 100 characters.
     * @param  list<Permission>  $permissionsHeld  The permissions the key holds at this moment: for a key given chosen permissions, those its maker's roles still give, and none while its maker is suspended.
     * @param  ?int  $expectedEverySeconds  Where set, the server expects a call at least this often, and says the key has gone quiet a minute after that. Calling at least twice in that time keeps it heard from.
     * @param  ?\DateTimeInterface  $endsAt  When the key stops working; null for no end.
     * @param  IntegrationKeyScreen  $screen  What an admin told this key to show while it waits. Always there.
     * @param  ?IntegrationKeyDemonstration  $demonstration  The demonstration an admin put this key in, which the thing behind it plays by itself while every access check from it is refused; null where it is in none, or the one it was in has ended.
     */
    public function __construct(
        public string $name,
        public array $permissionsHeld,
        public ?int $expectedEverySeconds,
        public ?\DateTimeInterface $endsAt,
        public IntegrationKeyScreen $screen,
        public ?IntegrationKeyDemonstration $demonstration,
    ) {}

    /**
     * The answer for the key that called.
     *
     * @param  IntegrationKeyRecord  $key  The key, live.
     * @param  KeyStanding  $standing  What it holds now.
     * @param  \DateTimeInterface  $now  The moment of the read, against which a demonstration lasts.
     *
     * @throws \InvalidArgumentException When the key's screen or demonstration holds what no setting of it writes.
     */
    public static function of(IntegrationKeyRecord $key, KeyStanding $standing, \DateTimeInterface $now): self
    {
        return new self($key->name, $standing->held, $key->expected_every_seconds, $key->ends_at, IntegrationKeyScreen::of($key->screen()), IntegrationKeyDemonstration::of($key->demonstrationAt($now)));
    }
}
