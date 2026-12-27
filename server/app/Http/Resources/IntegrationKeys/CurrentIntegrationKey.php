<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey as IntegrationKeyRecord;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\IntegrationKeys\KeyStatus;

/**
 * The state of the integration key that made the call, as the key itself reads it
 * (API-22, INT-14, HW-2): what it is called, what it may do now, its pace, which is how often it is
 * expected to call, when it ends, and the hardware it stands for, whole, with what that hardware is told
 * to show while it waits. The same for every key. It names no person, not the key's maker, none
 * of its addresses and nothing of another key.
 */
#[Example(['name' => 'Front door reader', 'grantedPermissions' => ['access.access.check'], 'heartbeatIntervalSeconds' => 60, 'expiresAt' => null])]
final readonly class CurrentIntegrationKey
{
    /**
     * @param  string  $name  What the admin called this key, at most 100 characters.
     * @param  list<Permission>  $grantedPermissions  The permissions the key holds at this moment: for a key given chosen permissions, what it was given, whatever becomes of its maker.
     * @param  ?int  $heartbeatIntervalSeconds  Its pace, the key's own number: where set, the server expects a call at least this often, and ten seconds after it the key has gone quiet and the hardware it is tied to, if any, is offline. Calling at least twice in that time keeps it seen.
     * @param  ?\DateTimeInterface  $expiresAt  When the key stops working; null for no end.
     * @param  ?Hardware  $hardware  The hardware this key stands for, as its own read gives it, with what it is told to show; null for a key that stands for no hardware. It names nobody and no key.
     */
    public function __construct(
        public string $name,
        #[AtMost(Permission::class)] public array $grantedPermissions,
        public ?int $heartbeatIntervalSeconds,
        public ?\DateTimeInterface $expiresAt,
        public ?Hardware $hardware,
    ) {}

    /**
     * The answer for the key that called.
     *
     * @param  IntegrationKeyRecord  $key  The key, live.
     * @param  KeyStatus  $standing  What it holds now.
     * @param  ?Hardware  $hardware  The answer for the hardware it stands for; null for none.
     */
    public static function of(IntegrationKeyRecord $key, KeyStatus $standing, ?Hardware $hardware): self
    {
        return new self($key->name, $standing->granted, $key->heartbeat_interval_seconds, $key->expires_at, $hardware);
    }
}
