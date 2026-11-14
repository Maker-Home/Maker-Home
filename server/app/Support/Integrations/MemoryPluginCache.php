<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Contracts\Capabilities\PluginCache;
use App\Contracts\Capabilities\PluginNonsense;
use App\Services\Integrations\OwnPluginCache;
use Psr\Clock\ClockInterface;

/**
 * A plugin's memory that lasts as long as the object (docs/design.md INT-6): what a plugin's own
 * tests hand it, beside a store in memory, where nothing outlives the test. The registry hands every
 * plugin it makes the one kept in the cache ({@see OwnPluginCache}).
 */
final class MemoryPluginCache implements PluginCache
{
    /** @var array<string, array{value: string, until: int}> The values, by key, with the second each runs out. */
    private array $values = [];

    /** @var array<string, int> The claims, by key, with the second each runs out. */
    private array $claims = [];

    /**
     * @param  ?ClockInterface  $clock  The time a value runs out by; the system's when null.
     */
    public function __construct(private readonly ?ClockInterface $clock = null) {}

    /**
     * The value under a key, while it has not run out.
     *
     * @param  string  $key  The key.
     */
    #[\Override]
    public function get(string $key): ?string
    {
        $kept = $this->values[$key] ?? null;

        return $kept !== null && $kept['until'] > $this->now() ? $kept['value'] : null;
    }

    /**
     * Keep a value under a key for a time.
     *
     * @param  string  $key  The key.
     * @param  string  $value  The value.
     * @param  int  $seconds  How long it is kept.
     *
     * @throws PluginNonsense When the time is out of range.
     */
    #[\Override]
    public function put(string $key, string $value, int $seconds): void
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new PluginNonsense('A value is kept for 1 to '.self::MAX_SECONDS.' seconds.');
        }
        $this->values[$key] = ['value' => $value, 'until' => $this->now() + $seconds];
    }

    /**
     * Claim a key for a time: free while no claim on it stands.
     *
     * @param  string  $key  The key.
     * @param  int  $seconds  How long the claim stands.
     *
     * @throws PluginNonsense When the time is out of range.
     */
    #[\Override]
    public function claim(string $key, int $seconds): bool
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new PluginNonsense('A key is claimed for 1 to '.self::MAX_SECONDS.' seconds.');
        }
        $held = $this->claims[$key] ?? null;
        if ($held !== null && $held > $this->now()) {
            return false;
        }
        $this->claims[$key] = $this->now() + $seconds;

        return true;
    }

    /**
     * The second it is now.
     */
    private function now(): int
    {
        return ($this->clock?->now() ?? new \DateTimeImmutable)->getTimestamp();
    }
}
