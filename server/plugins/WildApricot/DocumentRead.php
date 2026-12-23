<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

/**
 * Where a read of invoices, of payments or of the list of events stands between two pages
 * ({@see WildApricotImportSource}): whether it gives outlines, the account's offset from universal time,
 * the lists still to read (each of every contact, or of one contact; the list of events is the one list
 * of every event), the day the documents were made since where a moment narrows them, and of the list
 * being read the count the account gave before it was read, how many
 * times it has been read, where in it the next page starts, whether it has been read to its end, and the
 * ids it gave so far. A cursor carries all of it, packed, so the read keeps nothing between pages but the
 * cursor.
 */
final readonly class DocumentRead
{
    /**
     * @param  bool  $outline  Whether each document is given as its list shows it.
     * @param  int  $utcOffsetMinutes  The account's offset from universal time, in minutes.
     * @param  list<?int>  $scopes  The lists still to read after this one: a contact's id, or null for every contact's.
     * @param  int|false|null  $current  The list being read: a contact's id, null for every contact's, or false for none.
     * @param  ?int  $count  How many the account counted in it before it was read; null before it is counted.
     * @param  int  $reads  How many times it has been read, this one included.
     * @param  int  $position  How many of it the next page passes over.
     * @param  bool  $listed  Whether it has been read to its end.
     * @param  array<int, true>  $seen  The ids it gave so far, as keys.
     * @param  ?string  $since  The day, `Y-m-d`, every list of the read keeps to the documents made on or after; null for every day.
     */
    private function __construct(
        public bool $outline,
        public int $utcOffsetMinutes,
        public array $scopes,
        public int|false|null $current,
        public ?int $count,
        public int $reads,
        public int $position,
        public bool $listed,
        public array $seen,
        public ?string $since = null,
    ) {}

    /**
     * A read of some lists, none begun.
     *
     * @param  bool  $outline  Whether each document is given as its list shows it.
     * @param  int  $utcOffsetMinutes  The account's offset from universal time, in minutes.
     * @param  non-empty-list<?int>  $scopes  The lists: each a contact's id, or null for every contact's.
     * @param  ?string  $since  The day, `Y-m-d`, the lists keep to the documents made on or after; null for every day.
     */
    public static function begin(bool $outline, int $utcOffsetMinutes, array $scopes, ?string $since = null): self
    {
        return new self($outline, $utcOffsetMinutes, $scopes, false, null, 1, 0, false, [], $since);
    }

    /**
     * The next list begun, before it is counted.
     *
     * @throws \LogicException When no list is left.
     */
    public function next(): self
    {
        if ($this->scopes === []) {
            throw new \LogicException('No list is left to read.');
        }

        return new self($this->outline, $this->utcOffsetMinutes, array_slice($this->scopes, 1), $this->scopes[0], null, 1, 0, false, [], $this->since);
    }

    /**
     * The list counted before it is read.
     *
     * @param  int  $count  How many the account counted.
     */
    public function counted(int $count): self
    {
        return new self($this->outline, $this->utcOffsetMinutes, $this->scopes, $this->current, $count, $this->reads, 0, false, [], $this->since);
    }

    /**
     * The list read again from its start, since what it gave was not the whole as the account counts it.
     *
     * @param  int  $count  How many the account counts now.
     */
    public function again(int $count): self
    {
        return new self($this->outline, $this->utcOffsetMinutes, $this->scopes, $this->current, $count, $this->reads + 1, 0, false, [], $this->since);
    }

    /**
     * The list read whole: none is being read.
     */
    public function done(): self
    {
        return new self($this->outline, $this->utcOffsetMinutes, $this->scopes, false, null, 1, 0, false, [], $this->since);
    }

    /**
     * Some more of the list passed over, with the ids they gave.
     *
     * @param  int  $passed  How many.
     * @param  bool  $toItsEnd  Whether the list has now been read to its end.
     * @param  list<int>  $ids  The ids of those it gave.
     */
    public function passed(int $passed, bool $toItsEnd, array $ids): self
    {
        $seen = $this->seen;
        foreach ($ids as $id) {
            $seen[$id] = true;
        }

        return new self($this->outline, $this->utcOffsetMinutes, $this->scopes, $this->current, $this->count, $this->reads, $this->position + $passed, $toItsEnd, $seen, $this->since);
    }

    /**
     * The cursor of the read, packed.
     *
     * @param  string  $front  The front of a cursor of its type.
     */
    public function cursor(string $front): string
    {
        $packed = gzdeflate(json_encode([
            'o' => $this->outline,
            'z' => $this->utcOffsetMinutes,
            's' => $this->scopes,
            'c' => $this->current,
            'n' => $this->count,
            'r' => $this->reads,
            'p' => $this->position,
            'l' => $this->listed,
            'v' => array_keys($this->seen),
            'd' => $this->since,
        ], JSON_THROW_ON_ERROR), 9);

        return $front.rtrim(strtr(base64_encode($packed === false ? '' : $packed), '+/', '-_'), '=');
    }

    /**
     * The read a cursor this source gave stands at, or null for one it did not give.
     *
     * @param  string  $front  The front of a cursor of the type read.
     * @param  string  $cursor  The cursor.
     * @param  int  $maximumBytes  The most its contents may take once unpacked.
     */
    public static function fromCursor(string $front, string $cursor, int $maximumBytes): ?self
    {
        if (! str_starts_with($cursor, $front)) {
            return null;
        }
        $packed = base64_decode(strtr(substr($cursor, strlen($front)), '-_', '+/'), true);
        $text = $packed === false || $packed === '' ? false : @gzinflate($packed, $maximumBytes);
        if (! is_string($text)) {
            return null;
        }
        try {
            $data = json_decode($text, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (! is_array($data) || array_keys($data) !== ['o', 'z', 's', 'c', 'n', 'r', 'p', 'l', 'v', 'd']) {
            return null;
        }
        $isId = static fn (mixed $value): bool => is_int($value) && $value > 0;
        if (! is_bool($data['o']) || ! is_int($data['z']) || ! is_array($data['s']) || ! array_is_list($data['s'])
            || ! ($data['c'] === false || $data['c'] === null || $isId($data['c']))
            || ! ($data['n'] === null || (is_int($data['n']) && $data['n'] >= 0))
            || ! is_int($data['r']) || $data['r'] < 1 || ! is_int($data['p']) || $data['p'] < 0 || ! is_bool($data['l'])
            || ! is_array($data['v']) || ! array_is_list($data['v'])
            || ! ($data['d'] === null || (is_string($data['d']) && self::isDay($data['d'])))) {
            return null;
        }
        $scopes = [];
        foreach ($data['s'] as $scope) {
            if ($scope !== null && ! $isId($scope)) {
                return null;
            }
            $scopes[] = $scope;
        }
        $seen = [];
        foreach ($data['v'] as $id) {
            if (! $isId($id)) {
                return null;
            }
            $seen[$id] = true;
        }

        return new self($data['o'], $data['z'], $scopes, $data['c'], $data['n'], $data['r'], $data['p'], $data['l'], $seen, $data['d']);
    }

    /**
     * Whether a text is a day, `Y-m-d`.
     *
     * @param  string  $text  The text.
     */
    public static function isDay(string $text): bool
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $day !== false && $day->format('Y-m-d') === $text;
    }
}
