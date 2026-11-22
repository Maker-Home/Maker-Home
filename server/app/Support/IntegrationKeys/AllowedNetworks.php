<?php

declare(strict_types=1);

namespace App\Support\IntegrationKeys;

use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\IpRange;

/**
 * Where an integration key may be used from (docs/design.md API-22, SEC-60): the building's network, by
 * reference to the setting `buildingNetworkRanges`, and ranges of the key's own, each an address or a range
 * in canonical text. A key with no setting, null where this is asked, is used from anywhere. A setting
 * always names something: the building's network, a range, or both. It limits where a key works from and
 * nothing a key may do.
 */
final readonly class AllowedNetworks
{
    /** The most ranges of its own a key may list, as many as the building's network may. */
    public const int MOST_RANGES = IntegrationKeySettings::MOST_BUILDING_NETWORK_RANGES;

    /** The field that names the building's network, in the input, the answer and the stored value. */
    public const string BUILDING_NETWORK = 'buildingNetwork';

    /** The field that lists the key's own ranges. */
    public const string RANGES = 'ranges';

    /**
     * @param  bool  $buildingNetwork  Whether the key may be used from the building's network.
     * @param  list<string>  $ranges  The key's own addresses and ranges, each in canonical text, each once.
     *
     * @throws \InvalidArgumentException When it names nothing, or a range is not canonical, or is listed twice.
     */
    public function __construct(
        public bool $buildingNetwork,
        public array $ranges,
    ) {
        if (! $buildingNetwork && $ranges === []) {
            throw new \InvalidArgumentException('A key\'s allowed networks name the building\'s network or a range: none is no setting.');
        }
        foreach ($ranges as $range) {
            if (IpRange::parse($range)?->text() !== $range) {
                throw new \InvalidArgumentException('A key\'s allowed range is kept in its canonical text.');
            }
        }
        if (count($ranges) !== count(array_unique($ranges)) || count($ranges) > self::MOST_RANGES) {
            throw new \InvalidArgumentException('A key lists each range once, and at most '.self::MOST_RANGES.'.');
        }
    }

    /**
     * The building's network alone: what a hardware type's preset gives a device's key.
     */
    public static function building(): self
    {
        return new self(true, []);
    }

    /**
     * The setting from what was sent and checked ({@see self::problemOf()}): ranges read into their
     * canonical text.
     *
     * @param  bool  $buildingNetwork  Whether the building's network was named.
     * @param  list<string>  $ranges  The ranges as sent, each one that {@see self::problemOf()} passed.
     *
     * @throws \InvalidArgumentException When what was sent did not pass its check.
     */
    public static function fromSent(bool $buildingNetwork, array $ranges): self
    {
        $canonical = [];
        foreach ($ranges as $range) {
            $canonical[] = IpRange::parse($range)?->text() ?? throw new \InvalidArgumentException('A range was sent that its check passed and that is not one.');
        }

        return new self($buildingNetwork, $canonical);
    }

    /**
     * What is wrong with the ranges sent, by the index of the first entry that is wrong: an entry that is
     * not an address or a range, one that is all addresses (`/0`, which is "anywhere": clear the setting
     * in its place), and one that is the same range as an entry before it. Null when nothing is.
     *
     * @param  list<mixed>  $ranges  The entries as sent.
     * @return ?array{0: int, 1: string} The index, and the words of what is wrong with it.
     */
    public static function problemOf(array $ranges): ?array
    {
        $seen = [];
        foreach ($ranges as $index => $text) {
            $range = is_string($text) ? IpRange::parse($text) : null;
            if ($range === null) {
                return [$index, 'This is not an IP address or a range of them, such as 192.0.2.1/24.'];
            }
            if ($range->prefixLength === 0) {
                return [$index, 'This range is every address. Clear the allowed networks to let the key be used from anywhere.'];
            }
            if (in_array($range->text(), $seen, true)) {
                return [$index, 'This range is listed already.'];
            }
            $seen[] = $range->text();
        }

        return null;
    }

    /**
     * The setting as the key's column keeps it; null for none, and for what is not a setting.
     *
     * @param  ?array<array-key, mixed>  $stored  The column's value, decoded; null for none.
     */
    public static function fromStored(?array $stored): ?self
    {
        if ($stored === null || ! is_bool($stored[self::BUILDING_NETWORK] ?? null) || ! is_array($stored[self::RANGES] ?? null)) {
            return null;
        }
        $ranges = array_values(array_filter($stored[self::RANGES], static fn (mixed $range): bool => is_string($range)));

        return new self($stored[self::BUILDING_NETWORK], $ranges);
    }

    /**
     * The setting as the key's column keeps it.
     *
     * @return array{buildingNetwork: bool, ranges: list<string>}
     */
    public function toStored(): array
    {
        return [self::BUILDING_NETWORK => $this->buildingNetwork, self::RANGES => $this->ranges];
    }

    /**
     * Whether another setting names the same networks, its ranges in the same order.
     *
     * @param  ?self  $other  The other setting; null for none.
     */
    public function equals(?self $other): bool
    {
        return $other !== null && $other->buildingNetwork === $this->buildingNetwork && $other->ranges === $this->ranges;
    }

    /**
     * Whether an address is inside one of the key's own ranges.
     *
     * @param  string  $text  The address, canonical, or the word for a connection that is not a network address.
     */
    public function rangesHold(string $text): bool
    {
        $address = IpAddress::parse($text);
        if ($address === null) {
            return false;
        }
        foreach ($this->ranges as $range) {
            if (IpRange::parse($range)?->contains($address) === true) {
                return true;
            }
        }

        return false;
    }
}
