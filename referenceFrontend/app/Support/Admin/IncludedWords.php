<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\CertificationSummary;
use App\ApiClient\IncludedUnitType;
use App\ApiClient\IncludedWith;
use App\ApiClient\Item;
use App\ApiClient\ItemIncludedUnit;
use App\ApiClient\PlanSummary;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\ApiClient\RoleSummary;

/**
 * The words the admin's and the member's pages write for units included without charge (docs/design.md
 * SVC-11): what an item includes its units with, what a holding is included with, and what a holding no
 * longer included says. Every line reads the record its answer names by `type` ({@see self::name()}), so a
 * type the pages do not yet word is drawn by its record's name alone, and never as the value.
 */
final class IncludedWords
{
    /** What the Amount of a holding included now says. */
    public const string INCLUDED = 'Included';

    /** What the item's page says of an item whose units no plan includes. */
    public const string NO_PLAN = 'Included with no plan.';

    /**
     * The name of the record a row or a holding is included with, read from the property its `type` names.
     *
     * @param  IncludedWith|ItemIncludedUnit  $included  What the answer says it is included with.
     * @return ?string Null where the property its type names is not given, or the type is one this client does not know.
     */
    public static function name(IncludedWith|ItemIncludedUnit $included): ?string
    {
        $record = match ($included->type) {
            IncludedUnitType::Plan => $included->plan,
            IncludedUnitType::Role => $included->role,
            IncludedUnitType::Certification => $included->certification,
            default => null,
        };

        return $record instanceof PlanSummary || $record instanceof RoleSummary || $record instanceof CertificationSummary ? $record->name : null;
    }

    /**
     * What the item's page says under Units: `Included with: Supporting, 2 units; Family, 1 unit.`, or that
     * no plan includes them; null where the answer gives the person no rows.
     *
     * @param  Item  $item  The item.
     */
    public static function itemLine(Item $item): ?string
    {
        if ($item->includedUnits === null) {
            return null;
        }
        $rows = [];
        foreach ($item->includedUnits as $row) {
            $name = self::name($row);
            if ($name !== null) {
                $rows[] = $name.', '.self::units($row->units);
            }
        }

        return $rows === [] ? self::NO_PLAN : 'Included with: '.implode('; ', $rows).'.';
    }

    /**
     * A count of units: `1 unit`, `2 units`.
     *
     * @param  int  $units  How many.
     */
    public static function units(int $units): string
    {
        return $units.' '.($units === 1 ? 'unit' : 'units');
    }

    /**
     * Whether a holding is included now: the server names what it is included with, and it is active.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function includedNow(RecurringItem $holding): bool
    {
        return $holding->includedWith !== null && $holding->state === RecurringItemState::Active;
    }

    /**
     * Whether a holding was included and is no longer: the server names what it was included with, and it is
     * in grace or expired.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function noLongerIncluded(RecurringItem $holding): bool
    {
        return $holding->includedWith !== null && in_array($holding->state, [RecurringItemState::Grace, RecurringItemState::Expired], true);
    }

    /**
     * What a holding's Amount says: `Included` while it is included, its amount otherwise.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function amount(RecurringItem $holding): string
    {
        return self::includedNow($holding) ? self::INCLUDED : MembershipWords::money($holding->amount);
    }

    /**
     * The admin's line of a holding: `Included with Supporting` while it is included; `No longer included.
     * Kept until …` while it is in grace, and `No longer included. Expired after …` once it expired, its last day
     * before it expired being past; null where it was never included.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function adminLine(RecurringItem $holding): ?string
    {
        if (self::includedNow($holding) && $holding->includedWith !== null) {
            $name = self::name($holding->includedWith);

            return $name === null ? null : 'Included with '.$name;
        }
        if (self::noLongerIncluded($holding)) {
            return 'No longer included. '.($holding->state === RecurringItemState::Expired ? 'Expired after ' : 'Kept until ').MembershipWords::day($holding->graceEndsOn).'.';
        }

        return null;
    }

    /**
     * The member's line of a holding no longer included: `No longer included. Yours until …` while it is in
     * grace, and `No longer included. It was yours until …` once it expired.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function memberLine(RecurringItem $holding): string
    {
        return 'No longer included. '.($holding->state === RecurringItemState::Expired ? 'It was yours until ' : 'Yours until ').MembershipWords::day($holding->graceEndsOn).'.';
    }

    /**
     * What the page that buys says in place of the charge lines, where the take would be included with a
     * plan: `Included with your Supporting membership. No charge.`; null for any other type, which this
     * page does not yet word.
     *
     * @param  IncludedWith  $included  What the preview says it would be included with.
     */
    public static function buyLine(IncludedWith $included): ?string
    {
        if ($included->type !== IncludedUnitType::Plan || $included->plan === null) {
            return null;
        }

        return 'Included with your '.$included->plan->name.' membership. No charge.';
    }
}
