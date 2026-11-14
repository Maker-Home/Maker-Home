<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Enums\IntegrationKeys\UnusualKeyUse;
use App\Enums\RateLimits\SecurityEventKind;
use App\Http\Resources\IntegrationKeys\KeyUnusualUse;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\RateLimits\SecurityEvents;
use Carbon\CarbonImmutable;

/**
 * The recent unusual uses of integration keys (docs/design.md SEC-28, PRM-12, R144): the security events
 * counted about each key, a call from a new address ({@see KeyAddresses}) and a day far above its norm
 * ({@see KeyVolumes}), read back for the key's answer, so a system admin given the key in the security
 * events queue can see what happened, where or on which day, and when, before revoking it. They are the
 * rows the security events keep, which are purged by age, the newest first and at most {@see MOST} a key.
 */
final readonly class KeyUnusualUses
{
    /** The most uses given for one key. */
    public const int MOST = 20;

    /**
     * @param  SecurityEvents  $events  The counts.
     */
    public function __construct(private SecurityEvents $events) {}

    /**
     * The recent unusual uses of each of some keys, the newest first.
     *
     * @param  list<IntegrationKey>  $keys  The keys.
     * @return array<int, list<KeyUnusualUse>> By the key's row key; every key given has an entry.
     */
    public function of(array $keys): array
    {
        $uses = [];
        $byPublicId = [];
        foreach ($keys as $key) {
            $uses[$key->id] = [];
            $byPublicId[$key->public_id] = $key->id;
        }
        $kinds = array_map(static fn (UnusualKeyUse $use): SecurityEventKind => $use->eventKind(), UnusualKeyUse::cases());
        foreach ($this->events->aboutKeys($kinds, array_keys($byPublicId)) as $row) {
            [$keyId, $counted] = array_pad(explode(' ', (string) $row->subject, 2), 2, '');
            $kind = SecurityEventKind::tryFrom((string) $row->kind);
            $use = $kind === null ? null : UnusualKeyUse::counted($kind);
            $rowId = $byPublicId[$keyId] ?? null;
            if ($use === null || $rowId === null || count($uses[$rowId]) >= self::MOST) {
                continue;
            }
            $uses[$rowId][] = new KeyUnusualUse(
                $use,
                $use === UnusualKeyUse::NewAddress ? $counted : null,
                $use === UnusualKeyUse::UnusualVolume ? $counted : null,
                CarbonImmutable::parse((string) $row->first_at)->utc(),
            );
        }

        return $uses;
    }
}
