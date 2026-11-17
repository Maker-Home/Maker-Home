<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\BillingSwitch;

use App\ApiClient\ShadowChargeDifference;
use App\Services\Admin\Money\OrganizationDays;

/**
 * The filters of the Shadow billing page, as listShadowCharges takes them (docs/design.md MIG-15): the
 * first and the last day, and the difference a row shows. The difference is one of the five, any of
 * them, or none chosen for every row. Each is read from the address's query, and a value the list does
 * not take is dropped, so a link built from text nobody trusts asks the API only what the page would.
 */
final readonly class ShadowChargeFilters
{
    /** The query's value for a row that shows any difference. */
    public const string ANY = 'any';

    /**
     * @param  ?string  $from  The first day listed, `Y-m-d`.
     * @param  ?string  $until  The last day listed, `Y-m-d`.
     * @param  ShadowChargeDifference|string|null  $difference  The one difference a row shows, {@see ANY} for any of them, or null for every row.
     * @param  ?string  $cursor  The page of the list.
     */
    public function __construct(
        public ?string $from = null,
        public ?string $until = null,
        public ShadowChargeDifference|string|null $difference = null,
        public ?string $cursor = null,
    ) {}

    /**
     * The filters an address's query holds.
     *
     * @param  array<array-key, mixed>  $query  The query, as the request gives it.
     */
    public static function fromQuery(array $query): self
    {
        $text = static fn (string $name): ?string => isset($query[$name]) && is_string($query[$name]) && $query[$name] !== '' ? $query[$name] : null;
        $difference = $text('difference');

        return new self(
            OrganizationDays::day($text('from')),
            OrganizationDays::day($text('until')),
            $difference === self::ANY ? self::ANY : ShadowChargeDifference::tryFrom($difference ?? ''),
            $text('cursor'),
        );
    }

    /**
     * The differences as the operation's `differences` takes them: one, every one with a comma between,
     * or null for every row.
     */
    public function differences(): ?string
    {
        return match (true) {
            $this->difference instanceof ShadowChargeDifference => $this->difference->value,
            $this->difference === self::ANY => implode(',', array_map(static fn (ShadowChargeDifference $difference): string => $difference->value, ShadowChargeDifference::cases())),
            default => null,
        };
    }

    /**
     * The filters as the page's address writes them, without the page's cursor.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        return array_filter([
            'from' => $this->from,
            'until' => $this->until,
            'difference' => $this->difference instanceof ShadowChargeDifference ? $this->difference->value : $this->difference,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * How many of the filters are on.
     */
    public function active(): int
    {
        return count($this->query());
    }
}
