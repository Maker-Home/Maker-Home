<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\KeyAllowedNetworks;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * A key's allowed networks on the admin's pages (docs/design.md API-22, SEC-60): in words, as the
 * Hardware page and a key's page say them, and as the fields of a key's form send them. The form has a
 * box, Building network ({@see BUILDING_FIELD}), and a box of text with one IP address or range on each
 * line ({@see RANGES_FIELD}). Both left blank mean the key is used from any network.
 */
final readonly class KeyNetworks
{
    /** The box that names the building network. */
    public const string BUILDING_FIELD = 'buildingNetwork';

    /** The box of text with one address or range on each line. */
    public const string RANGES_FIELD = 'ranges';

    /** The words of a key used from any network. */
    public const string ANY = 'Any network';

    /** The words of the building network. */
    public const string BUILDING = 'Building network';

    /**
     * @param  bool  $buildingNetwork  Whether the building network is named.
     * @param  list<string>  $ranges  The key's own addresses and ranges, in their order.
     */
    public function __construct(
        public bool $buildingNetwork,
        public array $ranges,
    ) {}

    /**
     * What a key's form sent: each line trimmed, the empty ones left out.
     *
     * @param  Request  $request  The form.
     */
    public static function sent(Request $request): self
    {
        $ranges = array_map(trim(...), FormInput::lines($request, self::RANGES_FIELD));

        return new self(FormInput::ticked($request, self::BUILDING_FIELD), array_values(array_filter($ranges, static fn (string $range): bool => $range !== '')));
    }

    /**
     * What a key's form draws: what it sent, where it is drawn again after a refusal (the form's name is
     * among what it put back), and otherwise what it starts with.
     *
     * @param  Request  $request  The request, with what the last sending of the form put back.
     * @param  self  $otherwise  What the form starts with.
     */
    public static function drawn(Request $request, self $otherwise): self
    {
        if (! is_string($request->old('name'))) {
            return $otherwise;
        }
        $ranges = $request->old(self::RANGES_FIELD);
        $lines = preg_split('/\r\n|\r|\n/', is_string($ranges) ? $ranges : '') ?: [];

        return new self($request->old(self::BUILDING_FIELD) === '1', array_values(array_filter(array_map(trim(...), $lines), static fn (string $range): bool => $range !== '')));
    }

    /**
     * What a key holds, as its answer gives it; both blank where it is used from any network.
     *
     * @param  ?KeyAllowedNetworks  $networks  The key's allowed networks; null for any network.
     */
    public static function of(?KeyAllowedNetworks $networks): self
    {
        return $networks === null ? new self(false, []) : new self($networks->buildingNetwork, $networks->ranges);
    }

    /**
     * Whether both are blank, so the key is used from any network.
     */
    public function any(): bool
    {
        return ! $this->buildingNetwork && $this->ranges === [];
    }

    /**
     * Whether another names the same networks, in the same order.
     *
     * @param  self  $other  The other.
     */
    public function same(self $other): bool
    {
        return $this->buildingNetwork === $other->buildingNetwork && $this->ranges === $other->ranges;
    }

    /**
     * The networks in words: "Building network", the key's own addresses and ranges, both, or "Any
     * network".
     */
    public function words(): string
    {
        if ($this->any()) {
            return self::ANY;
        }

        return implode(', ', [...($this->buildingNetwork ? [self::BUILDING] : []), ...$this->ranges]);
    }

    /**
     * The ranges as the box of text draws them, one on each line.
     */
    public function lines(): string
    {
        return implode("\n", $this->ranges);
    }

    /**
     * What the server said of the key's own addresses and ranges, for the line under the box of text:
     * the words of the field that names them, and of each field that names one of them by its place, with
     * the line it stands on in front.
     *
     * @param  ?ShownRefusal  $refused  The refusal the last sending brought back.
     * @param  string  $field  The field of the ranges as the operation names it, as `allowedNetworks.ranges` or `ranges`.
     * @return list<string>
     */
    public static function rangeFaults(?ShownRefusal $refused, string $field): array
    {
        if ($refused === null) {
            return [];
        }
        $faults = [];
        foreach ($refused->fields as $name => $words) {
            if ($name === $field) {
                $faults[] = $words;
            } elseif (preg_match('/^'.preg_quote($field, '/').'\.(\d+)$/', (string) $name, $place) === 1) {
                $faults[] = 'Line '.((int) $place[1] + 1).': '.$words;
            }
        }

        return $faults;
    }
}
