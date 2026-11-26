<?php

declare(strict_types=1);

namespace App\Services\ShadowBilling;

use App\Contracts\Permissions\VisibleClassesOfMany;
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
 * was charged, so a caller is given a row only where they may see the payer's name and money. The list is
 * worked out whole, so it is kept whole (docs/design.md API-5): every filter, then the cut to the payers
 * the caller may see, asked once for every payer the filters keep, then the cursor, then the slice. Its
 * pages and its cursors count nobody else.
 */
final readonly class ShadowChargeList
{
    /**
     * @param  ShadowComparison  $comparison  The comparison.
     * @param  VisibleClassesOfMany  $visible  Whose name and money the caller may see, asked for every payer at once.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private ShadowComparison $comparison,
        private VisibleClassesOfMany $visible,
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
        $compared = array_values(array_filter($this->comparison->compare(), static fn (ComparedCharge $charge): bool => $filter->keeps($charge)));
        $people = [];
        foreach (Person::query()->whereKey(array_values(array_unique(array_map(static fn (ComparedCharge $charge): int => $charge->payerKey, $compared))))->get() as $person) {
            if ($filter->payerPersonId === null || $person->public_id === $filter->payerPersonId) {
                $people[$person->id] = $person;
            }
        }
        $seen = $people === [] ? [] : $this->visible->visibleClassesOfMany($caller, array_values($people));
        $shown = array_filter($people, static fn (Person $payer): bool => in_array(VisibilityClass::Name, $seen[$payer->public_id], true)
            && in_array(VisibilityClass::Money, $seen[$payer->public_id], true));
        $given = array_values(array_filter($compared, static fn (ComparedCharge $charge): bool => isset($shown[$charge->payerKey])));
        $kept = array_values(array_filter($given, static fn (ComparedCharge $charge): bool => $after === null || $charge->order() < $after));
        $more = count($kept) > $page->limit;
        $kept = array_slice($kept, 0, $page->limit);
        $last = $kept === [] ? null : $kept[count($kept) - 1]->order();

        return Page::counted(
            array_map(static fn (ComparedCharge $charge): ShadowCharge => self::answerOf($charge, $shown[$charge->payerKey]), $kept),
            $more && $last !== null ? $this->pager->seal(new Cursor(['onDay' => $last[0], 'expected' => $last[1], 'key' => $last[2]])) : null,
            $page,
            count($given),
        );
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
