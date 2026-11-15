<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

/**
 * What the mailing lists part's form requests share (docs/design.md MSG-3): the shape of a list's name, of
 * what it is for, and of an id.
 */
final class MailingListFields
{
    /** The longest name of a list. */
    public const int NAME_MAX = 200;

    /** The longest account of what a list is for. */
    public const int DESCRIPTION_MAX = 2000;

    /** What an id of a list, a plan or a role is. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /** One line of text with no control character. */
    public const string LINE_PATTERN = 'regex:/^[^\x00-\x1F\x7F]*$/';

    /** Text whose only control characters are a tab and a line's end. */
    public const string TEXT_PATTERN = 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/';

    /** The most lists one choice names. */
    public const int MOST_LISTS = 200;
}
