<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money as MoneyAnswer;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\ShadowBilling\ShadowCharge;
use App\Http\Resources\ShadowBilling\ShadowChargeCharged;
use App\Http\Resources\ShadowBilling\ShadowChargeExpected;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\ShadowBilling\ComparedCharge;
use App\Support\ShadowBilling\ShadowChargeFilter;
use Illuminate\Pagination\Cursor;

/**
 * The list of shadow billing's comparison (docs/design.md MIG-15, MIG-40, R129): each row as
 * {@see ShadowComparison} works it out, the newest day first, kept to a filter. A row tells what its payer
 * was charged, so a caller is given a row only where they may see the payer's name and money; the rows
 * of anyone else are left out before the list is paged, so its pages and its cursors count nobody else.
 */
final readonly class ShadowChargeList
{
    /**
     * @param  ShadowComparison  $comparison  The comparison.
     * @param  PermissionAnswer  $permissions  Whose name and money the caller may see.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private ShadowComparison $comparison,
        private PermissionAnswer $permissions,
        private CursorPager $pager,
    ) {}

    /**
     * One page of the comparison.
     *
     * @param  ShadowChargeFilter  $filter  What the list is kept to.
     * @param  PageRequest  $page  The page.
     * @param  Caller  $caller  Who asks.
     * @return Page<ShadowCharge>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(ShadowChargeFilter $filter, PageRequest $page, Caller $caller): Page|Refusal
    {
        $after = null;
        if ($page->cursor !== null) {
            $after = self::positionOf($this->pager->open($page->cursor));
            if ($after === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $compared = array_values(array_filter($this->comparison->compare(), static fn (ComparedCharge $charge): bool => $filter->keeps($charge)
            && ($after === null || $charge->order() < $after)));
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (ComparedCharge $charge): int => $charge->payerKey, $compared))))->get() as $person) {
            $people[$person->id] = $person;
        }
        $shown = [];
        $kept = [];
        foreach ($compared as $charge) {
            $payer = $people[$charge->payerKey] ?? null;
            if ($payer === null || ($filter->payerPersonId !== null && $payer->public_id !== $filter->payerPersonId)) {
                continue;
            }
            if (! ($shown[$payer->id] ??= $this->shows($caller, $payer))) {
                continue;
            }
            $kept[] = [$charge, $payer];
            if (count($kept) > $page->limit) {
                break;
            }
        }
        $more = count($kept) > $page->limit;
        $kept = array_slice($kept, 0, $page->limit);
        $last = $kept === [] ? null : $kept[count($kept) - 1][0]->order();

        return new Page(
            array_map(static fn (array $one): ShadowCharge => self::answerOf($one[0], $one[1]), $kept),
            $more && $last !== null ? $this->pager->seal(new Cursor(['onDay' => $last[0], 'expected' => $last[1], 'key' => $last[2]])) : null,
        );
    }

    /**
     * Whether the caller may see a payer's name and money.
     *
     * @param  Caller  $caller  Who asks.
     * @param  Person  $payer  The payer.
     */
    private function shows(Caller $caller, Person $payer): bool
    {
        $classes = $this->permissions->visibleClasses($caller, $payer->publicId());

        return in_array(VisibilityClass::Name, $classes, true) && in_array(VisibilityClass::Money, $classes, true);
    }

    /**
     * Where a cursor stands in the list; null for one this list did not give.
     *
     * @param  ?Cursor  $cursor  The cursor, opened.
     * @return ?array{0: string, 1: int, 2: int}
     */
    private static function positionOf(?Cursor $cursor): ?array
    {
        $values = $cursor?->toArray() ?? [];
        $onDay = $values['onDay'] ?? null;
        $expected = $values['expected'] ?? null;
        $key = $values['key'] ?? null;
        if (! is_string($onDay) || ! is_int($expected) || ! is_int($key)) {
            return null;
        }

        return [$onDay, $expected, $key];
    }

    /**
     * A row as the caller is given it.
     *
     * @param  ComparedCharge  $charge  The row.
     * @param  Person  $payer  Its payer.
     */
    private static function answerOf(ComparedCharge $charge, Person $payer): ShadowCharge
    {
        $expected = $charge->expected;
        $charged = $charge->charged;

        return new ShadowCharge(
            $expected === null ? null : self::idOf($expected->publicId),
            $charge->onDay,
            PersonSummary::of($payer),
            $expected === null ? null : self::idOf($expected->membershipId),
            $expected === null ? null : new ShadowChargeExpected(MoneyAnswer::of($expected->beforeTax), MoneyAnswer::of($expected->tax), MoneyAnswer::of($expected->total)),
            $charged === null ? null : new ShadowChargeCharged(
                self::idOf($charged->invoiceId),
                $charged->raisedOn,
                MoneyAnswer::of($charged->beforeTax),
                MoneyAnswer::of($charged->tax),
                MoneyAnswer::of($charged->total),
                MoneyAnswer::of($charged->paid),
            ),
            $charge->differences,
        );
    }

    /**
     * A stored public id as an id.
     *
     * @param  string  $value  The id as stored.
     *
     * @throws \LogicException For a value no record holds, which a stored id never is.
     */
    private static function idOf(string $value): PublicId
    {
        $id = PublicId::fromText($value);

        return $id instanceof PublicId ? $id : throw new \LogicException('A stored public id is always one.');
    }
}
