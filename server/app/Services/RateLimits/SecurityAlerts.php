<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Queues\QueueRecordType;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\Queues\FaultGroups;
use App\Support\PublicId;
use App\Support\Queues\FaultFingerprints;
use App\Support\Queues\FaultOccurrence;
use App\Support\Queues\FoldedFault;
use App\Support\Queues\QueueFact;
use App\Support\Queues\SecurityEventFacts;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\SecurityEventFold;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The items of the security events queue (docs/design.md SEC-28, QUE-2, QUE-4): the counts of the security
 * events that reached the number its type's setting gives, in one window. A count has no fact that changes
 * afterwards, so an item leaves when a person resolves it, or by age, once its newest count is older than the
 * hours another setting gives; a person's step (blocking the address, revoking the key) is theirs, and the
 * queue does none. The queue can post each new item to an admin channel, so a security event reaches a
 * person at once without a watch of its own: a post goes for each item and each moment it holds since.
 *
 * The windows of one type and one subject, with the limit's class and what it counts where they are a
 * limit's, are one item, by the fingerprint they share ({@see FaultFingerprints::ofSecurityEvent()}), folded
 * by {@see FaultGroups}: the sum of their counts since the last resolution, the earliest first and the latest
 * last, so one source that stays over a limit window after window is one item and one post. A window after
 * a resolution makes the item again, a new moment that is posted, marked as come back. A key calling from an
 * address it has not called from before, or calling far more on a day than its norm, is such an item too,
 * whose subject names the key and the address, so each new address is an item of its own, and its record is
 * the key, which a person opens to revoke it. Any other item's record is the fold itself, read by its id at
 * `/securityEvents/{id}` ({@see fold()}). An item's id is made from its fingerprint and says nothing of its
 * subject. Such an item carries the fold's type, class, what it counts and its subject, and how many events
 * its counts hold, so a person can act on it where it stands.
 */
final readonly class SecurityAlerts implements QueueReader
{
    /**
     * @param  SecurityEvents  $events  The counts.
     * @param  SettingsReader  $settings  Each type's number, and how long an item stays.
     * @param  ClockInterface  $clock  The time now.
     * @param  FaultGroups  $groups  Folds the counts into items.
     */
    public function __construct(
        private SecurityEvents $events,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private FaultGroups $groups,
    ) {}

    /**
     * Every item in the queue now.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        return $this->read($this->kept());
    }

    /**
     * How many items are in the queue now.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->items());
    }

    /**
     * The item an id names, while it is in the queue. The items are worked out from their counts, so the
     * queue is read to find it.
     *
     * @param  PublicId  $recordId  The item's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        foreach ($this->items() as $fact) {
            if ($fact->itemId()->value === $recordId->value) {
                return $fact;
            }
        }

        return null;
    }

    /**
     * The fold an item's id names, as it is read back now, whether or not it is still in the queue: what a
     * person reads to know which address or caller to block (SEC-28). The folds about a key are its own
     * record's, and none of them.
     *
     * @param  PublicId  $id  The item's id.
     * @return ?SecurityEventFold Null when no fold read back is named by it.
     */
    public function fold(PublicId $id): ?SecurityEventFold
    {
        foreach ($this->read(null) as $fact) {
            if ($fact->type === QueueRecordType::SecurityEvent && $fact->itemId()->value === $id->value && $fact->securityEvent !== null && $fact->group !== null) {
                return new SecurityEventFold(
                    $id,
                    $fact->securityEvent->type,
                    $fact->securityEvent->rateLimitClass?->value,
                    $fact->securityEvent->countedBy?->value,
                    $fact->securityEvent->subject,
                    $fact->group->count,
                    CarbonImmutable::instance($fact->since)->utc(),
                    CarbonImmutable::instance($fact->group->lastSeenAt)->utc(),
                );
            }
        }

        return null;
    }

    /**
     * The id the counts of one type, class and subject are an item under, whether or not the item is in the
     * queue now.
     *
     * @param  SecurityEventType  $type  The type.
     * @param  ?string  $rateLimitClass  The limit's class, for a limit.
     * @param  ?string  $countedBy  What the limit counts, for a limit.
     * @param  string  $subject  What the counts are against.
     * @return ?PublicId Null when no count of them past its number is read back.
     */
    public function itemId(SecurityEventType $type, ?string $rateLimitClass, ?string $countedBy, string $subject): ?PublicId
    {
        foreach ($this->events->reachedWindows([$type->value => $this->least()[$type->value]], null) as $row) {
            if ($row->rate_limit_class === $rateLimitClass && $row->counted_by === $countedBy && $row->subject === $subject) {
                return $this->groups->id(QueueKey::SecurityEvents, self::recordType($type->value), FaultFingerprints::ofSecurityEvent($type->value, $rateLimitClass, $countedBy, $subject));
            }
        }

        return null;
    }

    /**
     * The items the counts read back make: those with a window past its number last counted since a moment,
     * or every one.
     *
     * @param  ?CarbonImmutable  $kept  The earliest an item's newest count may be; null for every item read back.
     * @return list<QueueFact>
     */
    private function read(?CarbonImmutable $kept): array
    {
        $occurrences = [QueueRecordType::SecurityEvent->value => [], QueueRecordType::IntegrationKey->value => []];
        $facts = [];
        foreach ($this->events->reachedWindows($this->least(), $kept) as $row) {
            $type = SecurityEventType::tryFrom((string) $row->type);
            if ($type === null) {
                continue;
            }
            $rateLimitClass = is_string($row->rate_limit_class) ? $row->rate_limit_class : null;
            $countedBy = is_string($row->counted_by) ? $row->counted_by : null;
            $subject = (string) $row->subject;
            $fingerprint = FaultFingerprints::ofSecurityEvent($type->value, $rateLimitClass, $countedBy, $subject);
            $facts[$fingerprint] = new SecurityEventFacts(
                $type,
                $rateLimitClass === null ? null : RateLimitClass::tryFrom($rateLimitClass),
                $countedBy === null ? null : CountedBy::tryFrom($countedBy),
                $subject,
                0,
            );
            $occurrences[self::recordType($type->value)->value][] = new FaultOccurrence($fingerprint, (int) $row->id, (string) $row->public_id, CarbonImmutable::parse((string) $row->first_at), CarbonImmutable::parse((string) $row->last_at), (int) $row->count);
        }
        $items = [];
        foreach ($occurrences as $recordType => $listed) {
            $type = QueueRecordType::from($recordType);
            foreach ($this->groups->foldListed(QueueKey::SecurityEvents, $type, $listed, $kept, $this->span()) as $folded) {
                $item = $this->itemOf($type, $folded, $facts[$folded->group->fingerprint]);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * The item a fold of counts makes: about its key, for counts about a key, and otherwise about the fold
     * itself, with what it says for a person to act on.
     *
     * @param  QueueRecordType  $type  The type of record of the item.
     * @param  FoldedFault  $folded  The fold.
     * @param  SecurityEventFacts  $facts  The type, class and subject of its counts.
     */
    private function itemOf(QueueRecordType $type, FoldedFault $folded, SecurityEventFacts $facts): ?QueueFact
    {
        $title = $facts->type->words();
        if ($type === QueueRecordType::IntegrationKey) {
            $keyId = PublicId::fromText(explode(' ', $facts->subject, 2)[0]);

            return $keyId instanceof PublicId ? new QueueFact($type, $keyId, null, $folded->since, title: $title, group: $folded->group) : null;
        }

        return new QueueFact($type, $folded->group->id, null, $folded->since, securityEvent: new SecurityEventFacts(
            $facts->type,
            $facts->rateLimitClass,
            $facts->countedBy,
            $facts->subject,
            $folded->group->count,
        ), title: $title, group: $folded->group);
    }

    /**
     * The type of record an item of counts of a type is about: the key, for a type whose subject is a key.
     *
     * @param  string  $type  The type of the counts.
     */
    private static function recordType(string $type): QueueRecordType
    {
        return in_array($type, SecurityEvents::KEY_TYPES, true) ? QueueRecordType::IntegrationKey : QueueRecordType::SecurityEvent;
    }

    /**
     * The least count of each type for it to be an item.
     *
     * @return array<string, int>
     */
    private function least(): array
    {
        $least = [];
        foreach (SecurityEventType::cases() as $type) {
            $least[$type->value] = max(1, $this->settings->integer(RateLimitSettings::alertAt($type)));
        }

        return $least;
    }

    /**
     * The hours an item stays after its newest count, in seconds.
     */
    private function span(): int
    {
        return max(1, $this->settings->integer(RateLimitSettings::SECURITY_ALERT_HOURS)) * 3600;
    }

    /**
     * The earliest moment an item's newest count may be for it to stay in the queue.
     */
    private function kept(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->subSeconds($this->span());
    }
}
