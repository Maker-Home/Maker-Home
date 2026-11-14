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
 * the hours the queue keeps them; the counts are read back over twice those hours, the start of that
 * reach moving in steps of the hours, so one source that never stops is posted again once in each such
 * step, as an item named by the first count still read, and not once a window.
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
        [$keys, $folds, $kept] = $this->read();
        $items = [];
        foreach ($keys as [$keyId, $since]) {
            $items[] = new QueueFact(QueueRecordKind::IntegrationKey, $keyId, null, $since->toDateTimeImmutable());
        }
        foreach ($folds as $held) {
            if ($held['last']->getTimestamp() > $kept) {
                $items[] = new QueueFact(QueueRecordKind::SecurityEvent, $held['id'], null, $held['since']->toDateTimeImmutable());
            }
        }

        return $items;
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
     * The item about one key or one fold of counts, while it is in the queue: the items are read and the
     * one named is kept; they are only the counts past their number within twice the hours the queue keeps
     * them.
     *
     * @param  PublicId  $recordId  The key's id, or the fold's id as an item gives it.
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
        return $this->read()[1][self::fold($kind->value, $rateLimitClass, $countedBy, $subject)]['id'] ?? null;
    }

    /**
     * The counts read back, as the keys' items and the folds, with the earliest moment a fold's last count
     * may be to stay in the queue.
     *
     * @return array{0: array<string, array{0: PublicId, 1: CarbonImmutable}>, 1: array<string, array{id: PublicId, since: CarbonImmutable, last: CarbonImmutable}>, 2: int}
     */
    private function read(): array
    {
        $least = [];
        foreach (SecurityEventKind::cases() as $kind) {
            $least[$kind->value] = max(1, $this->settings->integer(RateLimitSettings::alertAt($kind)));
        }
        $hours = max(1, $this->settings->integer(RateLimitSettings::SECURITY_ALERT_HOURS));
        $now = CarbonImmutable::instance($this->clock->now())->utc();
        $kept = $now->subHours($hours)->getTimestamp();
        $span = $hours * 3600;
        $reach = CarbonImmutable::createFromTimestampUTC(intdiv($now->getTimestamp(), $span) * $span - $span);
        $keys = [];
        $folds = [];
        foreach ($this->events->pastCounts($least, $reach) as $row) {
            $first = CarbonImmutable::parse((string) $row->first_at)->utc();
            $last = CarbonImmutable::parse((string) $row->last_at)->utc();
            $keyId = in_array($row->kind, [SecurityEventKind::KeyNewAddress->value, SecurityEventKind::KeyUnusualVolume->value], true)
                ? PublicId::fromText(explode(' ', (string) $row->subject)[0]) : null;
            if ($keyId instanceof PublicId) {
                if ($last->getTimestamp() > $kept && (! isset($keys[$keyId->value]) || $first->greaterThan($keys[$keyId->value][1]))) {
                    $keys[$keyId->value] = [$keyId, $first];
                }

                continue;
            }
            $countId = PublicId::fromText((string) $row->public_id);
            if (! $countId instanceof PublicId) {
                continue;
            }
            $fold = self::fold(
                (string) $row->kind,
                is_string($row->rate_limit_class) ? $row->rate_limit_class : null,
                is_string($row->counted_by) ? $row->counted_by : null,
                (string) $row->subject,
            );
            $held = $folds[$fold] ?? null;
            $restarts = $held === null || $first->getTimestamp() - $held['last']->getTimestamp() > $span;
            $folds[$fold] = [
                'id' => $restarts ? $countId : $held['id'],
                'since' => $restarts ? $first : $held['since'],
                'last' => $held === null || $last->greaterThan($held['last']) ? $last : $held['last'],
            ];
        }

        return [$keys, $folds, $kept];
    }

    /**
     * The key a fold is held under while the counts are read: the kind, class, what is counted and the
     * subject, one a line. It never leaves this class.
     *
     * @param  string  $kind  The kind's value.
     * @param  ?string  $rateLimitClass  The limit's class, for a limit.
     * @param  ?string  $countedBy  What the limit counts, for a limit.
     * @param  string  $subject  What the counts are against.
     */
    private static function fold(string $kind, ?string $rateLimitClass, ?string $countedBy, string $subject): string
    {
        return implode("\n", [$kind, $rateLimitClass ?? '', $countedBy ?? '', $subject]);
    }
}
