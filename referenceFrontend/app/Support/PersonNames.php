<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The words and the size of a person's two name fields on every form that asks them (docs/design.md
 * MEM-13): the legal name, as the person's government ID shows it, and the display name, which other
 * people see. Each is one line of free text, never split into a first and a last name.
 */
final readonly class PersonNames
{
    /** The most characters either name takes, as the contract allows. */
    public const int MAX_LENGTH = 200;

    /** The most characters the reason for a change of a locked legal name takes, as the contract allows. */
    public const int REASON_MAX_LENGTH = 500;

    /** The legal name's label. */
    public const string LEGAL_LABEL = 'Legal name';

    /** The legal name's hint. */
    public const string LEGAL_HINT = 'As your government ID shows it.';

    /** The legal name's hint where one person gives another's, as a payer adding a person to their plan. */
    public const string LEGAL_HINT_OTHER = 'As their government ID shows it.';

    /** The display name's label. */
    public const string DISPLAY_LABEL = 'Display name';

    /** The display name's hint on a form that makes a person, where it may be left empty. */
    public const string DISPLAY_HINT_NEW = 'What other people see. Leave it empty to use your legal name.';

    /** The display name's hint on a form that changes a person. */
    public const string DISPLAY_HINT_CHANGE = 'What other people see.';
}
