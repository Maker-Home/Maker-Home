<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Where one source's items of a merged list's page begin ({@see MergedPager}, docs/design.md API-5): the
 * point a page goes on from, said in that source's own terms.
 *
 * A source's items come by their moment, newest first, and at one moment by their key, byte by byte, the
 * greater first. That order is total and never changes, so the items after one of a source's own are
 * found again from that item's moment and key. A source whose items are rows keeps to the bound with
 * {@see keep()} and {@see ordered()}, and one that works items out in code with {@see admits()} and
 * {@see compare()}.
 *
 * There are four bounds toward the older items, which a source answers newest first. From the newest, for
 * a first page. Before a moment, every item at it excluded, for a source that comes before the point's
 * own among items at one moment. At or before a moment, every item at it included, for a source that
 * comes after it. And after one of the source's own items: every item older than that item's moment, and
 * the items at that moment whose key comes after it.
 *
 * Each of the last three has a mirror toward the newer items, for the page before a point: after a
 * moment, at or after a moment, and before one of the source's own items. Under a mirror a source answers
 * the items newer than the point, oldest first.
 */
final readonly class MergedBound
{
    /** How a moment is written into a statement: in UTC, to the microsecond, with its offset. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ?\DateTimeImmutable  $moment  The point's moment; null for no bound.
     * @param  bool  $momentIncluded  Whether items at the moment itself are let through: all of them, or,
     *                                with {@see $key}, those on this bound's side of that item.
     * @param  ?string  $key  The key of the source's own item at the moment that the page goes on from;
     *                        null where no item of the source is the point.
     * @param  bool  $mirrored  Whether the bound lets through the items newer than the point, oldest first,
     *                          in place of the older, newest first.
     */
    private function __construct(
        public ?\DateTimeImmutable $moment,
        public bool $momentIncluded,
        public ?string $key,
        public bool $mirrored,
    ) {}

    /**
     * Every item, from the newest.
     */
    public static function newest(): self
    {
        return new self(null, true, null, false);
    }

    /**
     * The items older than a moment, none at it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public static function before(\DateTimeImmutable $moment): self
    {
        return new self($moment, false, null, false);
    }

    /**
     * The items at a moment or older, every one at it.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public static function atOrBefore(\DateTimeImmutable $moment): self
    {
        return new self($moment, true, null, false);
    }

    /**
     * The items after one of the source's own: older than its moment, or at its moment with a key that
     * comes after its key, byte by byte.
     *
     * @param  \DateTimeImmutable  $moment  The item's moment.
     * @param  string  $key  The item's key.
     */
    public static function afterLine(\DateTimeImmutable $moment, string $key): self
    {
        return new self($moment, true, $key, false);
    }

    /**
     * The mirror of {@see before()}: the items newer than a moment, none at it, oldest first.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public static function after(\DateTimeImmutable $moment): self
    {
        return new self($moment, false, null, true);
    }

    /**
     * The mirror of {@see atOrBefore()}: the items at a moment or newer, every one at it, oldest first.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     */
    public static function atOrAfter(\DateTimeImmutable $moment): self
    {
        return new self($moment, true, null, true);
    }

    /**
     * The mirror of {@see afterLine()}: the items before one of the source's own, oldest first: newer than
     * its moment, or at its moment with a key that comes before its key, byte by byte.
     *
     * @param  \DateTimeImmutable  $moment  The item's moment.
     * @param  string  $key  The item's key.
     */
    public static function beforeLine(\DateTimeImmutable $moment, string $key): self
    {
        return new self($moment, true, $key, true);
    }

    /**
     * Whether an item at this moment may be let through, by its moment alone: at the moment of a source's
     * own item, some may be, and the key decides which.
     *
     * @param  \DateTimeImmutable  $at  The item's moment.
     */
    public function admitsMoment(\DateTimeImmutable $at): bool
    {
        if ($this->moment === null) {
            return true;
        }
        if ($this->mirrored) {
            return $this->momentIncluded ? $at >= $this->moment : $at > $this->moment;
        }

        return $this->momentIncluded ? $at <= $this->moment : $at < $this->moment;
    }

    /**
     * Whether an item is let through, by its moment and, at the moment of the source's own item the bound
     * is set from, by its key.
     *
     * @param  \DateTimeImmutable  $at  The item's moment.
     * @param  string  $key  The item's key.
     */
    public function admits(\DateTimeImmutable $at, string $key): bool
    {
        if ($this->moment === null || $this->key === null || $at != $this->moment) {
            return $this->admitsMoment($at);
        }

        return $this->mirrored ? strcmp($key, $this->key) > 0 : strcmp($key, $this->key) < 0;
    }

    /**
     * The order of two items in the bound's direction, for a sort: below nought where the first comes
     * first. Newest first and the greater key first; under a mirror, oldest first and the lesser key first.
     *
     * @param  \DateTimeImmutable  $oneAt  The first item's moment.
     * @param  string  $oneKey  The first item's key.
     * @param  \DateTimeImmutable  $otherAt  The second item's moment.
     * @param  string  $otherKey  The second item's key.
     */
    public function compare(\DateTimeImmutable $oneAt, string $oneKey, \DateTimeImmutable $otherAt, string $otherKey): int
    {
        $newestFirst = ($otherAt <=> $oneAt) ?: strcmp($otherKey, $oneKey);

        return $this->mirrored ? -$newestFirst : $newestFirst;
    }

    /**
     * Keep a query to the rows the bound lets through.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query  The query; changed in place.
     * @param  string  $momentColumn  The column of a row's moment.
     * @param  literal-string  $keyColumn  The column of a row's key, compared byte by byte.
     */
    public function keep(EloquentBuilder|QueryBuilder $query, string $momentColumn, string $keyColumn): void
    {
        if ($this->moment === null) {
            return;
        }
        $moment = $this->moment->setTimezone(new \DateTimeZone('UTC'))->format(self::MOMENT_FORMAT);
        $beyond = $this->mirrored ? '>' : '<';
        if ($this->key === null) {
            $query->where($momentColumn, $this->momentIncluded ? $beyond.'=' : $beyond, $moment);

            return;
        }
        $key = $this->key;
        $keyBeyond = $keyColumn.' COLLATE "C" '.($this->mirrored ? '>' : '<').' ?';
        $query->where(static fn (EloquentBuilder|QueryBuilder $beyondPoint): EloquentBuilder|QueryBuilder => $beyondPoint
            ->where($momentColumn, $beyond, $moment)
            ->orWhere(static fn (EloquentBuilder|QueryBuilder $same): EloquentBuilder|QueryBuilder => $same->where($momentColumn, '=', $moment)->whereRaw($keyBeyond, [$key])));
    }

    /**
     * Order a query in the bound's direction: by its moment and then its key, byte by byte, newest and
     * greatest first, or under a mirror oldest and least first.
     *
     * @template TQuery of EloquentBuilder<*>|QueryBuilder
     *
     * @param  TQuery  $query  The query; changed in place.
     * @param  string  $momentColumn  The column of a row's moment.
     * @param  literal-string  $keyColumn  The column of a row's key.
     * @return TQuery The same query.
     */
    public function ordered(EloquentBuilder|QueryBuilder $query, string $momentColumn, string $keyColumn): EloquentBuilder|QueryBuilder
    {
        $query->orderBy($momentColumn, $this->mirrored ? 'asc' : 'desc')->orderByRaw($keyColumn.($this->mirrored ? ' COLLATE "C" ASC' : ' COLLATE "C" DESC'));

        return $query;
    }
}
