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
 * longer included says, each for a plan, a role or a certification. Every line reads the record its answer
 * names by `type` ({@see self::name()}), and a type this client does not know is drawn by nothing, never as
 * the value. It also words each type in the item form's choice of Type.
 */
final class IncludedWords
{
    /** What the Amount of a holding included now says. */
    public const string INCLUDED = 'Included';

    /** What the item's page says of an item whose units no plan includes. */
    public const string NO_PLAN = 'Included with no plan.';

    /**
     * A type as the item form's choice of Type writes it.
     *
     * @param  IncludedUnitType  $type  The type.
     */
    public static function typeLabel(IncludedUnitType $type): string
    {
        return match ($type) {
            IncludedUnitType::Plan => 'Plan',
            IncludedUnitType::Role => 'Role',
            IncludedUnitType::Certification => 'Certification',
        };
    }

    /**
     * What the item form says of a type whose records the person may not list, its choice drawn disabled.
     *
     * @param  IncludedUnitType  $type  The type.
     */
    public static function cannotSee(IncludedUnitType $type): string
    {
        return match ($type) {
            IncludedUnitType::Plan => 'You can\'t see the plans.',
            IncludedUnitType::Role => 'You can\'t see the roles.',
            IncludedUnitType::Certification => 'You can\'t see the certifications.',
        };
    }

    /**
     * The name of a row's record as the item's page lists it: a plan's by its name alone, a role's and a
     * certification's with their type, `Shop steward (role)`.
     *
     * @param  ItemIncludedUnit  $row  The row.
     * @return ?string Null where its record is not given.
     */
    public static function rowName(ItemIncludedUnit $row): ?string
    {
        $name = self::name($row);

        return match (true) {
            $name === null => null,
            $row->type === IncludedUnitType::Role => $name.' (role)',
            $row->type === IncludedUnitType::Certification => $name.' (certification)',
            default => $name,
        };
    }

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
     * What the item's page says under Units: `Included with: Supporting, 2 units; Shop steward (role), 1 unit.`, or that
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
            $name = self::rowName($row);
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
     * The admin's line of a holding: `Included with Supporting`, `Included with the role Shop steward` or
     * `Included with the certification Laser cutter` while it is included; `No longer included.
     * Kept until …` while it is in grace, and `No longer included. Expired after …` once it expired, its last day
     * before it expired being past; null where it was never included.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    public static function adminLine(RecurringItem $holding): ?string
    {
        if (self::includedNow($holding) && $holding->includedWith !== null) {
            $name = self::name($holding->includedWith);

            return match (true) {
                $name === null => null,
                $holding->includedWith->type === IncludedUnitType::Role => 'Included with the role '.$name,
                $holding->includedWith->type === IncludedUnitType::Certification => 'Included with the certification '.$name,
                default => 'Included with '.$name,
            };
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
     * What the page that buys says in place of the charge lines, where the take would be included:
     * `Included with your Supporting membership. No charge.`, `Included with your role Shop steward. No
     * charge.` or `Included with your Laser cutter certification. No charge.`; null where the record is not
     * given or the type is one this client does not know.
     *
     * @param  IncludedWith  $included  What the preview says it would be included with.
     */
    public static function buyLine(IncludedWith $included): ?string
    {
        $name = self::name($included);

        return match (true) {
            $name === null => null,
            $included->type === IncludedUnitType::Plan => 'Included with your '.$name.' membership. No charge.',
            $included->type === IncludedUnitType::Role => 'Included with your role '.$name.'. No charge.',
            $included->type === IncludedUnitType::Certification => 'Included with your '.$name.' certification. No charge.',
            default => null,
        };
    }
}
