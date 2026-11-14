<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Queues\QueueRecordKind;
use App\Enums\RateLimits\SecurityEventKind;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The items of the security events queue (docs/design.md SEC-28, QUE-2, QUE-4): each count of the
 * security events that reached the number its kind's setting gives, in one window, last counted within
 * the hours another setting gives. A count has no fact that changes afterwards, so it leaves by age, as a
 * logged error leaves the system faults queue; a person's step (blocking the address, revoking the key)
 * is theirs, and the queue does none. The queue can post each new item to an admin channel, so a
 * security event reaches a person at once without a watch of its own.
 *
 * A key calling from an address it has not called from before is one item about that key, the record a
 * person opens to revoke it, whatever the number of new addresses, since the first. Every other count is
 * an item of its own, about no person, whose id is made from its row key under a key of this part's own:
 * the same count always has the same id, and nobody can work a row key out of it.
 */
final readonly class SecurityAlerts implements QueueReader
{
    /** The derived key that makes an id for a count. */
    public const string ID_PURPOSE_NAME = 'securityEventIds';

    /**
     * @param  SecurityEvents  $events  The counts.
     * @param  SettingsReader  $settings  Each kind's number, and how long an item stays.
     * @param  Keyring  $keyring  The key an id of a count is made under.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private SecurityEvents $events,
        private SettingsReader $settings,
        private Keyring $keyring,
        private ClockInterface $clock,
    ) {}

    /**
     * Every count in the queue now.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $least = [];
        foreach (SecurityEventKind::cases() as $kind) {
            $least[$kind->value] = max(1, $this->settings->integer(RateLimitSettings::alertAt($kind)));
        }
        $since = CarbonImmutable::instance($this->clock->now())->utc()->subHours(max(1, $this->settings->integer(RateLimitSettings::SECURITY_ALERT_HOURS)));
        $items = [];
        $keys = [];
        foreach ($this->events->pastCounts($least, $since) as $row) {
            $first = CarbonImmutable::parse((string) $row->first_at)->toDateTimeImmutable();
            $keyId = $row->kind === SecurityEventKind::KeyNewAddress->value ? PublicId::fromText(explode(' ', (string) $row->subject)[0]) : null;
            if ($keyId instanceof PublicId) {
                $keys[$keyId->value] ??= new QueueFact(QueueRecordKind::IntegrationKey, $keyId, null, $first);

                continue;
            }
            $items[] = new QueueFact(QueueRecordKind::SecurityEvent, $this->countId((int) $row->id), null, $first);
        }

        return [...array_values($keys), ...$items];
    }

    /**
     * How many counts are in the queue now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * The item about one key or one count, while it is in the queue. A count's id is made under a key and
     * cannot be read back to its row, so the counts in the queue are read and the one named is kept; they
     * are only those past their number within the hours the queue keeps them.
     *
     * @param  PublicId  $recordId  The key's id, or the count's id as an item gives it.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        foreach ($this->items() as $item) {
            if ($item->recordId->value === $recordId->value) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The id of a count as an item gives it.
     *
     * @param  int  $rowKey  The count's row key.
     */
    public function countId(int $rowKey): PublicId
    {
        $key = $this->keyring->derivedKey(new KeyPurpose(self::ID_PURPOSE_NAME, 1));

        return PublicId::fromBits(substr(hash_hmac('sha256', 'securityEvent:'.$rowKey, $key, true), 0, 16));
    }
}
