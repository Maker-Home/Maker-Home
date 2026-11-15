<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\SettingsReader;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Support\Api\StandardRefusals;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\IntegrationKeys\KeyDemonstration;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Psr\Clock\ClockInterface;

/**
 * Putting integration keys in a demonstration and taking them out of it (docs/design.md R576, D240,
 * AUD-1): the one place it is set. Each act replaces the whole, in one transaction, under a lock on the
 * key read again inside it, so of a setting and a clearing at once one goes after the other. A key that
 * is revoked or past its end is not changed. Where nothing changes nothing is written, so one change is
 * one audit entry under whoever made it. A demonstration that has ended is none: clearing it changes
 * nothing that is read, and so writes nothing either.
 */
final readonly class KeyDemonstrations
{
    /**
     * @param  ConnectionInterface  $database  The transaction of each act.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  How long a demonstration lasts where no end is given.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * Put a key in a demonstration, in place of any it was in. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @param  string  $name  What it plays, of the shape a layout's name has.
     * @param  ?\DateTimeImmutable  $endsAt  When it ends, later than now and at most a day ahead; null
     *                                       for as many minutes ahead as the setting says.
     * @return IntegrationKey|Refusal The key as it now stands, or a refusal with code `notFound` for a key
     *                                that is revoked, past its end, or gone, by the time it is locked.
     *
     * @throws \InvalidArgumentException When the name is not of its shape.
     */
    public function set(IntegrationKey $key, string $name, ?\DateTimeImmutable $endsAt): IntegrationKey|Refusal
    {
        $now = $this->now();
        $demonstration = new KeyDemonstration($name, $endsAt ?? $now->addMinutes($this->settings->integer(IntegrationKeySettings::DEMONSTRATION_MINUTES))->toDateTimeImmutable());

        return $this->change($key, $now, $demonstration);
    }

    /**
     * Take a key out of any demonstration. The caller has its actor set.
     *
     * @param  IntegrationKey  $key  The key the path named, read before the transaction.
     * @return IntegrationKey|Refusal The key as it now stands, or a refusal with code `notFound` for a key
     *                                that is revoked, past its end, or gone, by the time it is locked.
     */
    public function clear(IntegrationKey $key): IntegrationKey|Refusal
    {
        return $this->change($key, $this->now(), null);
    }

    /**
     * Replace the demonstration a key is in.
     *
     * @param  IntegrationKey  $key  The key, read before the transaction.
     * @param  CarbonImmutable  $now  The moment of the act.
     * @param  ?KeyDemonstration  $demonstration  The demonstration; null for none.
     */
    private function change(IntegrationKey $key, CarbonImmutable $now, ?KeyDemonstration $demonstration): IntegrationKey|Refusal
    {
        return $this->database->transaction(function () use ($key, $now, $demonstration): IntegrationKey|Refusal {
            $locked = IntegrationKey::query()->whereKey($key->id)->lockForUpdate()->first();
            if ($locked === null || ! $locked->isLiveAt($now)) {
                return StandardRefusals::notFound();
            }
            if ($demonstration === null && $locked->demonstrationAt($now) === null) {
                return $locked;
            }
            $locked->demonstrate($demonstration);
            if ($locked->isDirty()) {
                $locked->save();
            }

            return $locked;
        });
    }

    /**
     * The time now, in UTC.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc();
    }
}
