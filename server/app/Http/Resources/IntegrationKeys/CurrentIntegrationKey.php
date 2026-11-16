<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Support\IntegrationKeys\KeyStanding;

/**
 * The state of the integration key that made the call, as the key itself reads it (docs/design.md
 * API-22, INT-14, D38): what it is called, what it may do now, its pace, which is how often it is
 * expected to call, when it ends, and the hardware it stands for, whole, with what that hardware is told to show while it waits
 * and the demonstration it is in. The same for every key. It names no person, not the key's maker, none
 * of its addresses and nothing of another key.
 */
final readonly class CurrentIntegrationKey
{
    /**
     * @param  string  $name  What the admin called this key, at most 100 characters.
     * @param  list<Permission>  $permissionsHeld  The permissions the key holds at this moment: for a key given chosen permissions, those its maker's roles still give, and none while its maker is suspended.
     * @param  ?int  $heartbeatIntervalSeconds  Its pace: where set, the server expects a call at least this often. For a hardware's key it is the pace of the hardware's type in x-catalogues.hardwareTypes, and the hardware is offline ten seconds after it; for any other key it is the key's own number, and the key has gone quiet ten seconds after it. Calling at least twice in that time keeps it seen.
     * @param  ?\DateTimeInterface  $expiresAt  When the key stops working; null for no end.
     * @param  ?Hardware  $hardware  The hardware this key stands for, as its own read gives it, with what it is told to show and the demonstration it is in, which it plays by itself while every access check from it is refused; null for a key that stands for no hardware. It names nobody and no key.
     */
    public function __construct(
        public string $name,
        public array $permissionsHeld,
        public ?int $heartbeatIntervalSeconds,
        public ?\DateTimeInterface $expiresAt,
        public ?Hardware $hardware,
    ) {}

    /**
     * The answer for the key that called.
     *
     * @param  IntegrationKeyRecord  $key  The key, live.
     * @param  KeyStanding  $standing  What it holds now.
     * @param  ?Hardware  $hardware  The answer for the hardware it stands for; null for none.
     */
    public static function of(IntegrationKeyRecord $key, KeyStanding $standing, ?Hardware $hardware): self
    {
        return new self($key->name, $standing->held, $hardware === null ? $key->heartbeat_interval_seconds : $hardware->type->heartbeatIntervalSeconds(), $key->expires_at, $hardware);
    }
}
