<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The type of one filter of an admin list (docs/design.md ADM-1), which says what its address holds and
 * how the list's bar draws it. Six carry every filter the lists have: one of a few choices, an enum of
 * the contract; yes or no; a record, such as a plan, chosen among those the API lists; a person, by their
 * id, chosen by a search of the roll; a range of days, which names two fields, and a third where the
 * operation also takes it by a preset; and text. A choice, yes or no, a record and a person are menus of
 * radios; a range of days and text are fields. Each belongs to the bar's one form, so nothing is sent until
 * its Apply.
 */
enum ListFilterType: string
{
    case Choice = 'choice';
    case YesOrNo = 'yesOrNo';
    case Record = 'record';
    case Person = 'person';
    case Days = 'days';
    case Text = 'text';

    /**
     * Whether the bar draws it as a menu of radios, and not as fields.
     */
    public function isMenu(): bool
    {
        return match ($this) {
            self::Choice, self::YesOrNo, self::Record, self::Person => true,
            self::Days, self::Text => false,
        };
    }
}
