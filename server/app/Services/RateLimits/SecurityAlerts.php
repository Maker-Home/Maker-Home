<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\Queues\QueueReader;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Queues\QueueRecordKind;
use App\Enums\RateLimits\SecurityEventKind;
use App\Support\PublicId;
use App\Support\Queues\QueueFact;
use App\Support\Queues\SecurityEventFacts;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\RateLimits\SecurityEventFold;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * The items of the security events queue (docs/design.md SEC-28, QUE-2, QUE-4): the counts of the security
 * events that reached the number its kind's setting gives, in one window, last counted within the hours
 * another setting gives. A count has no fact that changes afterwards, so it leaves by age, as a logged
 * error leaves the system faults queue; a person's step (blocking the address, revoking the key) is
 * theirs, and the queue does none. The queue can post each new item to an admin channel, so a security
 * event reaches a person at once without a watch of its own: a post goes for each item and each moment it
 * holds since.
 *
 * A key calling from an address it has not called from before, or calling far more on a day than its
 * norm, is one item about that key, the record a person opens to revoke it, held since the newest such
 * count: so each new address is a new moment, posted again and ending a take of the item, however many came before it.
 * Every other count is folded with the others of its kind, class and subject into one item, about no
 * person, so one source that stays over a limit for window after window is one item and one post. The
 * item is named by the random id stored with the row of the fold's first count: nobody can work a subject
 * or a row key out of it, and it does not change when the master key is replaced, so a take or a note
 * stays with its item (SEC-64). It is held since the first of its counts after a quiet spell as long as
 * the hours the queue keeps them. The database folds the counts ({@see SecurityEvents::folds()}), so a read
 * is one row a subject: each fold is read back from the step of those hours before the one its newest
 * count is in, so one source that never stops is posted again once in each such step, as an item named
 * by the first count still read, and not once a window, while a fold that stopped keeps its id and its
 * first moment until it leaves. What a fold says, for a person to act on, is {@see fold()}.
 * Such an item carries the fold's kind, class, what it counts and its subject, and how many events its
 * counts read back hold since its first, so a person can act on it where it stands.
 */
final readonly class SecurityAlerts implements QueueReader
{
    /**
     * @param  SecurityEvents  $events  The counts.
     * @param  SettingsReader  $settings  Each kind's number, and how long an item stays.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private SecurityEvents $events,
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * Every item in the queue now.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $items = [];
        foreach ($this->events->keyCounts($this->least(), $this->kept()) as $row) {
            $item = $this->keyItem($row);
            if ($item !== null) {
                $items[] = $item;
            }
        }
        $kept = $this->kept()->getTimestamp();
        foreach ($this->foldsRead(null) as $fold) {
            if ($fold->last->getTimestamp() > $kept) {
                $items[] = $this->foldItem($fold);
            }
        }

        return $items;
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
     * The item about one key or one fold of counts, while it is in the queue, read for that key or that
     * fold alone.
     *
     * @param  PublicId  $recordId  The key's id, or the fold's id as an item gives it.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        foreach ($this->events->keyCounts($this->least(), $this->kept(), $recordId->value) as $row) {
            $item = $this->keyItem($row);
            if ($item !== null) {
                return $item;
            }
        }
        $fold = $this->fold($recordId);
        if ($fold === null || $fold->last->getTimestamp() <= $this->kept()->getTimestamp()) {
            return null;
        }

        return $this->foldItem($fold);
    }

    /**
     * The item about a fold, with what the fold says for a person to act on.
     *
     * @param  SecurityEventFold  $fold  The fold.
     */
    private function foldItem(SecurityEventFold $fold): QueueFact
    {
        return new QueueFact(QueueRecordKind::SecurityEvent, $fold->id, null, $fold->since->toDateTimeImmutable(), securityEvent: new SecurityEventFacts(
            $fold->kind,
            $fold->rateLimitClass === null ? null : RateLimitClass::tryFrom($fold->rateLimitClass),
            $fold->countedBy === null ? null : CountedBy::tryFrom($fold->countedBy),
            $fold->subject,
            $fold->count,
        ));
    }

    /**
     * The fold an item's id names, as it is read back now, whether or not it is still in the queue: what
     * a person reads to know which address or caller to block (SEC-28).
     *
     * @param  PublicId  $id  The item's id.
     * @return ?SecurityEventFold Null when no fold read back is named by it.
     */
    public function fold(PublicId $id): ?SecurityEventFold
    {
        foreach ($this->foldsRead($id->value) as $fold) {
            if ($fold->id->value === $id->value) {
                return $fold;
            }
        }

        return null;
    }

    /**
     * The id the counts of one kind, class and subject are folded under now: the stored id of the first
     * count of the fold that is read back, whether or not the fold is still in the queue.
     *
     * @param  SecurityEventKind  $kind  The kind.
     * @param  ?string  $rateLimitClass  The limit's class, for a limit.
     * @param  ?string  $countedBy  What the limit counts, for a limit.
     * @param  string  $subject  What the counts are against.
     * @return ?PublicId Null when no count of them past its number is read back.
     */
    public function itemId(SecurityEventKind $kind, ?string $rateLimitClass, ?string $countedBy, string $subject): ?PublicId
    {
        foreach ($this->foldsRead(null) as $fold) {
            if ($fold->kind === $kind && $fold->rateLimitClass === $rateLimitClass && $fold->countedBy === $countedBy && $fold->subject === $subject) {
                return $fold->id;
            }
        }

        return null;
    }

    /**
     * The folds read back now, folded by the database: from the start of the step before the one now, so
     * a fold whose newest count is in the step before keeps the reach it had then.
     *
     * @param  ?string  $countId  Only the fold of the count this id names; null for every fold.
     * @return list<SecurityEventFold>
     */
    private function foldsRead(?string $countId): array
    {
        $span = $this->span();
        $readFrom = CarbonImmutable::createFromTimestampUTC(intdiv(CarbonImmutable::instance($this->clock->now())->getTimestamp(), $span) * $span - 2 * $span);
        $folds = [];
        foreach ($this->events->folds($this->least(), $span, $readFrom, $countId) as $row) {
            $id = PublicId::fromText((string) $row->public_id);
            $kind = SecurityEventKind::tryFrom((string) $row->kind);
            if (! $id instanceof PublicId || $kind === null) {
                continue;
            }
            $folds[] = new SecurityEventFold(
                $id,
                $kind,
                is_string($row->rate_limit_class) ? $row->rate_limit_class : null,
                is_string($row->counted_by) ? $row->counted_by : null,
                (string) $row->subject,
                (int) $row->total,
                CarbonImmutable::parse((string) $row->since)->utc(),
                CarbonImmutable::parse((string) $row->last_at)->utc(),
            );
        }

        return $folds;
    }

    /**
     * The item about a key, from its counts.
     *
     * @param  \stdClass  $row  The key's id and the first moment of its newest count.
     */
    private function keyItem(\stdClass $row): ?QueueFact
    {
        $keyId = PublicId::fromText((string) $row->key_id);

        return $keyId instanceof PublicId
            ? new QueueFact(QueueRecordKind::IntegrationKey, $keyId, null, CarbonImmutable::parse((string) $row->since)->utc()->toDateTimeImmutable())
            : null;
    }

    /**
     * The least count of each kind for it to be an item.
     *
     * @return array<string, int>
     */
    private function least(): array
    {
        $least = [];
        foreach (SecurityEventKind::cases() as $kind) {
            $least[$kind->value] = max(1, $this->settings->integer(RateLimitSettings::alertAt($kind)));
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
